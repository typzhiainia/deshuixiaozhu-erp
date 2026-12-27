<?php
namespace App\Models;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    public const STAFF_ROLES = ['driver'=>'配送员', 'finance'=>'供应商财务', 'unit_finance'=>'单位财务'];

    public function canFulfill(): bool
    {
        return in_array($this->role, ['admin', 'driver'], true);
    }

    public function canSeePrices(): bool
    {
        return in_array($this->role, ['admin', 'finance'], true);
    }

    public function canReadInvoices(): bool
    {
        return $this->canSeePrices() || $this->role === 'unit_finance';
    }

    protected $fillable = ['username', 'name', 'role', 'unit_id', 'password', 'active'];
    protected $hidden = ['password', 'remember_token'];
    protected function casts(): array
    {
        return ['active'=>'boolean', 'password'=>'hashed', 'unit_id'=>'integer', 'auth_version'=>'integer'];
    }
}
