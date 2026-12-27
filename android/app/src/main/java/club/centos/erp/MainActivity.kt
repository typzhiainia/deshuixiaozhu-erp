package club.centos.erp

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Bundle
import android.os.Environment
import android.provider.MediaStore
import android.webkit.CookieManager
import android.webkit.MimeTypeMap
import android.webkit.URLUtil
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Toast
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout
import java.io.File

class MainActivity : AppCompatActivity() {

    companion object {
        private const val SERVER_URL = "https://erp.centos.club"
        private const val CAMERA_CACHE_DIR = "camera"
        private const val KEY_CAMERA_IMAGE_URI = "camera_image_uri"
        private const val KEY_CAMERA_IMAGE_PATH = "camera_image_path"
        private const val STALE_FILE_MAX_AGE_MS = 24 * 60 * 60 * 1000L

        private val ALLOWED_EXTERNAL_SCHEMES = setOf("http", "https", "tel", "mailto", "sms")
        private val EXTENSION_MIME_MAP = mapOf(
            ".xlsx" to "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
            ".xls" to "application/vnd.ms-excel",
            ".csv" to "text/csv",
            ".pdf" to "application/pdf",
            ".jpg" to "image/jpeg",
            ".jpeg" to "image/jpeg",
            ".png" to "image/png",
            ".gif" to "image/gif",
            ".webp" to "image/webp"
        )
    }

    private val allowedHost: String? by lazy { Uri.parse(SERVER_URL).host?.lowercase() }

    private lateinit var webView: WebView
    private lateinit var swipeRefresh: SwipeRefreshLayout
    private var filePathCallback: ValueCallback<Array<Uri>>? = null
    private var cameraImageUri: Uri? = null
    private var cameraImagePath: String? = null
    private var pendingMimeTypes: List<String> = emptyList()
    private var pendingAllowMultiple: Boolean = false

    private val cameraPermissionLauncher =
        registerForActivityResult(ActivityResultContracts.RequestPermission()) { granted ->
            launchFileChooser(
                includeCamera = granted,
                mimeTypes = pendingMimeTypes,
                allowMultiple = pendingAllowMultiple
            )
        }

    private val fileChooserLauncher =
        registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { result ->
            val callback = filePathCallback ?: return@registerForActivityResult
            var uris: Array<Uri>? = null
            var usedCameraFile = false

            if (result.resultCode == Activity.RESULT_OK) {
                val clipData = result.data?.clipData
                val dataUri = result.data?.data
                uris = when {
                    clipData != null && clipData.itemCount > 0 -> {
                        Array(clipData.itemCount) { i -> clipData.getItemAt(i).uri }
                    }
                    dataUri != null -> arrayOf(dataUri)
                    cameraImageUri != null -> {
                        usedCameraFile = true
                        arrayOf(cameraImageUri!!)
                    }
                    else -> null
                }
            }

            if (!usedCameraFile) {
                deleteCurrentCameraTempFile()
            }
            callback.onReceiveValue(uris)
            filePathCallback = null
            cameraImageUri = null
            cameraImagePath = null
        }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        cleanupStaleCameraFiles()
        if (savedInstanceState != null) {
            cameraImageUri = savedInstanceState.getString(KEY_CAMERA_IMAGE_URI)?.let { Uri.parse(it) }
            cameraImagePath = savedInstanceState.getString(KEY_CAMERA_IMAGE_PATH)
        }

        swipeRefresh = SwipeRefreshLayout(this).apply {
            setColorSchemeColors(0xFF0B7A3C.toInt())
        }
        webView = WebView(this)
        swipeRefresh.addView(webView)
        swipeRefresh.setOnChildScrollUpCallback { _, _ -> webView.scrollY > 0 }
        setContentView(swipeRefresh)

        window.statusBarColor = 0xFF0B7A3C.toInt()

        with(webView.settings) {
            javaScriptEnabled = true
            domStorageEnabled = true
            databaseEnabled = true
            allowFileAccess = false
            allowContentAccess = true
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            userAgentString = "$userAgentString DeshuiERPApp/1.0"
        }

        swipeRefresh.setOnRefreshListener {
            webView.reload()
        }

        webView.setDownloadListener { url, userAgent, contentDisposition, mimetype, _ ->
            enqueueDownload(url, userAgent, contentDisposition, mimetype)
        }

        webView.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(view: WebView?, request: WebResourceRequest?): Boolean {
                val uri = request?.url ?: return false
                val scheme = uri.scheme?.lowercase().orEmpty()
                val host = uri.host?.lowercase().orEmpty()

                if (scheme == "https" && !allowedHost.isNullOrEmpty() && host == allowedHost) {
                    return false
                }
                if (scheme.isEmpty() || scheme !in ALLOWED_EXTERNAL_SCHEMES) {
                    Toast.makeText(this@MainActivity, "不支持的链接协议", Toast.LENGTH_SHORT).show()
                    return true
                }
                try {
                    startActivity(Intent(Intent.ACTION_VIEW, uri))
                } catch (_: ActivityNotFoundException) {
                    Toast.makeText(this@MainActivity, "未找到可打开此链接的应用", Toast.LENGTH_SHORT).show()
                }
                return true
            }

            override fun onPageFinished(view: WebView?, url: String?) {
                swipeRefresh.isRefreshing = false
            }
        }

        webView.webChromeClient = object : WebChromeClient() {
            override fun onShowFileChooser(
                webView: WebView?,
                callback: ValueCallback<Array<Uri>>?,
                fileChooserParams: FileChooserParams?
            ): Boolean {
                filePathCallback?.onReceiveValue(null)
                filePathCallback = callback

                val mimeTypes = resolveMimeTypes(fileChooserParams?.acceptTypes)
                val allowMultiple = fileChooserParams?.mode == FileChooserParams.MODE_OPEN_MULTIPLE
                val shouldOfferCamera = (fileChooserParams?.isCaptureEnabled == true) ||
                    mimeTypes.any { it.startsWith("image/") }

                pendingMimeTypes = mimeTypes
                pendingAllowMultiple = allowMultiple

                if (shouldOfferCamera &&
                    ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.CAMERA)
                    != PackageManager.PERMISSION_GRANTED
                ) {
                    cameraPermissionLauncher.launch(Manifest.permission.CAMERA)
                } else {
                    launchFileChooser(
                        includeCamera = shouldOfferCamera,
                        mimeTypes = mimeTypes,
                        allowMultiple = allowMultiple
                    )
                }
                return true
            }
        }

        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (webView.canGoBack()) {
                    webView.goBack()
                } else {
                    finish()
                }
            }
        })

        if (savedInstanceState == null) {
            webView.loadUrl(SERVER_URL)
        } else {
            webView.restoreState(savedInstanceState)
        }
    }

    private fun resolveMimeTypes(acceptTypes: Array<String>?): List<String> {
        if (acceptTypes.isNullOrEmpty()) return emptyList()
        val resolved = linkedSetOf<String>()
        for (raw in acceptTypes) {
            for (part in raw.split(',')) {
                val token = part.trim().lowercase()
                if (token.isEmpty()) continue
                when {
                    token.contains('/') -> resolved.add(token)
                    token.startsWith('.') -> {
                        val mapped = EXTENSION_MIME_MAP[token]
                            ?: MimeTypeMap.getSingleton().getMimeTypeFromExtension(token.removePrefix("."))
                        if (!mapped.isNullOrEmpty()) resolved.add(mapped)
                    }
                    else -> {
                        val mapped = EXTENSION_MIME_MAP[".$token"]
                            ?: MimeTypeMap.getSingleton().getMimeTypeFromExtension(token)
                        if (!mapped.isNullOrEmpty()) resolved.add(mapped)
                    }
                }
            }
        }
        return resolved.toList()
    }

    private fun launchFileChooser(
        includeCamera: Boolean,
        mimeTypes: List<String>,
        allowMultiple: Boolean
    ) {
        val contentIntent = Intent(Intent.ACTION_GET_CONTENT).apply {
            addCategory(Intent.CATEGORY_OPENABLE)
            when {
                mimeTypes.isEmpty() || mimeTypes.contains("*/*") -> {
                    type = "*/*"
                }
                mimeTypes.size == 1 -> {
                    type = mimeTypes.first()
                }
                else -> {
                    type = "*/*"
                    putExtra(Intent.EXTRA_MIME_TYPES, mimeTypes.toTypedArray())
                }
            }
            if (allowMultiple) {
                putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true)
            }
        }

        val title = if (includeCamera) "拍照或选择凭证图片" else "选择文件"
        val chooser = Intent.createChooser(contentIntent, title)
        if (includeCamera) {
            val cameraDir = File(cacheDir, CAMERA_CACHE_DIR).apply { mkdirs() }
            val photoFile = File(cameraDir, "pod_${System.currentTimeMillis()}.jpg")
            val uri = FileProvider.getUriForFile(this, "$packageName.fileprovider", photoFile)
            cameraImageUri = uri
            cameraImagePath = photoFile.absolutePath

            val takePictureIntent = Intent(MediaStore.ACTION_IMAGE_CAPTURE).apply {
                putExtra(MediaStore.EXTRA_OUTPUT, uri)
                addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION)
            }
            chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, arrayOf(takePictureIntent))
        } else {
            cameraImageUri = null
            cameraImagePath = null
        }

        try {
            fileChooserLauncher.launch(chooser)
        } catch (_: ActivityNotFoundException) {
            deleteCurrentCameraTempFile()
            filePathCallback?.onReceiveValue(null)
            filePathCallback = null
            cameraImageUri = null
            cameraImagePath = null
            Toast.makeText(this, "未找到可用的文件选择器", Toast.LENGTH_SHORT).show()
        }
    }

    private fun enqueueDownload(
        url: String?,
        userAgent: String?,
        contentDisposition: String?,
        mimetype: String?
    ) {
        if (url.isNullOrBlank()) return
        val parsed = Uri.parse(url)
        val scheme = parsed.scheme?.lowercase().orEmpty()
        if (scheme !in setOf("http", "https")) {
            Toast.makeText(this, "不支持的下载链接", Toast.LENGTH_SHORT).show()
            return
        }
        try {
            val fileName = URLUtil.guessFileName(url, contentDisposition, mimetype)
            val request = DownloadManager.Request(parsed).apply {
                if (!mimetype.isNullOrBlank()) setMimeType(mimetype)
                CookieManager.getInstance().getCookie(url)?.let { addRequestHeader("Cookie", it) }
                if (!userAgent.isNullOrBlank()) addRequestHeader("User-Agent", userAgent)
                setTitle(fileName)
                setDescription("正在下载文件…")
                setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
                setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, fileName)
            }
            val dm = getSystemService(Context.DOWNLOAD_SERVICE) as DownloadManager
            dm.enqueue(request)
            Toast.makeText(this, "开始下载：$fileName", Toast.LENGTH_SHORT).show()
        } catch (_: Exception) {
            Toast.makeText(this, "下载失败，请稍后重试", Toast.LENGTH_SHORT).show()
        }
    }

    private fun cleanupStaleCameraFiles() {
        val dir = File(cacheDir, CAMERA_CACHE_DIR)
        if (!dir.exists()) return
        val cutoff = System.currentTimeMillis() - STALE_FILE_MAX_AGE_MS
        dir.listFiles()?.forEach { file ->
            if (file.isFile && file.name.startsWith("pod_") && file.lastModified() < cutoff) {
                file.delete()
            }
        }
    }

    private fun deleteCurrentCameraTempFile() {
        val path = cameraImagePath ?: return
        val file = File(path)
        if (file.exists() && file.name.startsWith("pod_")) {
            file.delete()
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        webView.saveState(outState)
        cameraImageUri?.let { outState.putString(KEY_CAMERA_IMAGE_URI, it.toString()) }
        cameraImagePath?.let { outState.putString(KEY_CAMERA_IMAGE_PATH, it) }
    }
}
