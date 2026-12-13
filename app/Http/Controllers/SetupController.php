<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\OperationLog;
use App\Services\ProductOrder;
use App\Services\Quantity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SetupController
{
    public function manage(Request $request)
    {
        $units=DB::table('units')->orderBy('id')->get();
        $filters = $request->validate([
            'q' => 'nullable|string|max:80',
            'category' => 'nullable|string|max:40',
            'stock' => 'nullable|in:available,unpriced,inactive',
            'per_page' => 'nullable|integer|in:15,30,50',
        ]);
        $query = $filters['q'] ?? '';
        $selectedCategory = $filters['category'] ?? '';
        $stock = $filters['stock'] ?? '';
        $perPage = (int) ($filters['per_page'] ?? 15);
        $categories = collect(ProductOrder::CATEGORIES)
            ->merge(DB::table('products')->distinct()->pluck('category'))
            ->unique()->values();
        $products = ProductOrder::apply(DB::table('products')
            ->when($query !== '', fn ($items) => $items->whereLike('name', '%'.$query.'%'))
            ->when($selectedCategory !== '', fn ($items) => $items->where('category', $selectedCategory))
            ->when($stock === 'available', fn ($items) => $items->where('active', true)->whereNotNull('price_cents'))
            ->when($stock === 'unpriced', fn ($items) => $items->where('active', true)->whereNull('price_cents'))
            ->when($stock === 'inactive', fn ($items) => $items->where('active', false)))
            ->paginate($perPage)
            ->withQueryString()
            ->fragment('products');
        $buyers=DB::table('users')->where('role','buyer')->get()->keyBy('unit_id');
        $staffAccounts=User::whereIn('role',array_keys(User::STAFF_ROLES))->orderBy('role')->orderBy('name')->get();
        return view('portal',compact('staffAccounts','units','products','buyers','query','categories','selectedCategory','stock','perPage')+['page'=>'manage']);
    }

    public function unit(Request $request)
    {
        $id=$request->integer('id');
        $buyer=DB::table('users')->where(['unit_id'=>$id,'role'=>'buyer'])->first();
        $data=$request->validate(['id'=>'nullable|exists:units,id','name'=>['required','string','max:100',Rule::unique('units')->ignore($id)],
            'contact'=>'required|string|max:60','phone'=>'required|string|max:40','address'=>'required|string|max:220',
            'username'=>['required','alpha_dash:ascii','max:60',Rule::unique('users')->ignore($buyer?->id)],
            'account_password'=>[$buyer?'nullable':'required','string','min:10',function ($attribute,$value,$fail) {
                if (strlen($value)>72) $fail('密码最多 72 字节。');
            }],'active'=>'required|boolean']);
        DB::transaction(function () use ($data,$buyer,$id) {
            $values=collect($data)->only(['name','contact','phone','address'])->all()+['updated_at'=>now()];
            if ($id) DB::table('units')->whereId($id)->update($values);
            $unit=$id?:DB::table('units')->insertGetId($values+['created_at'=>now()]);
            $account=['username'=>$data['username'],'name'=>$data['name'],'role'=>'buyer','active'=>$data['active'],'unit_id'=>$unit];
            if (!empty($data['account_password'])) $account['password']=$data['account_password'];
            if ($buyer) User::findOrFail($buyer->id)->update($account);
            else User::create($account);
        },3);
        return back()->with('message','单位和账号已保存。');
    }

    public function product(Request $request)
    {
        $id=$request->integer('id');
        $data=$request->validate(['id'=>'nullable|exists:products,id',
            'name'=>['required','string','max:80',Rule::unique('products')->where('spec',$request->input('spec'))->where('measure',$request->input('measure'))->ignore($id)],
            'category'=>'required|string|max:40','spec'=>'required|string|max:80','measure'=>'required|string|max:12','active'=>'required|boolean','price'=>'required','trace_required'=>'sometimes|boolean',
            'remove_image'=>'nullable|boolean',
            'image'=>'nullable|image|mimes:jpg,jpeg,png,webp|max:5120|dimensions:max_width=4096,max_height=4096']);
        $removeImage = $request->boolean('remove_image');
        $data['price_cents']=Quantity::parse($data['price']);
        unset($data['id'],$data['price'],$data['image'],$data['remove_image']);
        $data['updated_at']=now();
        $disk = Storage::disk('local');
        $path = null;
        if ($file = $request->file('image')) {
            $path = $file->storeAs('product-images', Str::uuid().'.'.$file->extension(), 'local');
            if (!$path) {
                throw ValidationException::withMessages(['image' => '图片保存失败，请重试。']);
            }
            $data['image'] = $path;
        } elseif ($removeImage) {
            $data['image'] = null;
        }

        try {
            $previous = DB::transaction(function () use ($id, $data, $request) {
                if (!$id) {
                    DB::table('products')->insert($data + ['created_at' => now()]);
                    return null;
                }

                $product = DB::table('products')->lockForUpdate()->find($id);
                abort_unless($product, 404);
                if (($data['measure'] !== $product->measure || $data['spec'] !== $product->spec)
                    && (DB::table('stock_movements')->where('product_id',$id)->lockForUpdate()->first()
                        || DB::table('order_lines as l')->join('orders as o','o.id','=','l.order_id')
                            ->where('l.product_id',$id)->where('o.status','submitted')->exists())) {
                    throw ValidationException::withMessages(['measure'=>'已有库存流水或未完成订单，请新增商品以更换规格或单位。']);
                }
                DB::table('products')->whereId($id)->update($data);
                if ((int)$product->price_cents !== (int)$data['price_cents'] || $product->price_cents === null) {
                    OperationLog::record($request->user()->id,'修改商品基础价',$product->name,
                        ['原单价（分）'=>$product->price_cents,'新单价（分）'=>$data['price_cents']]);
                }
                return $product->image;
            }, 3);
        } catch (\Throwable $error) {
            if ($path) $disk->delete($path);
            throw $error;
        }

        if (($path || $removeImage) && $previous && str_starts_with($previous, 'product-images/')) {
            $disk->delete($previous);
        }

        return back()->with('message','商品已保存。');
    }
}
