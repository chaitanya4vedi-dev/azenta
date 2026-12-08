package in.ashki.azenta;

import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.print.PrintManager;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.LinearLayout;
import android.widget.Toast;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;
import java.io.ByteArrayInputStream;
import java.util.Arrays;
import java.util.HashSet;
import java.util.Set;

public final class BusinessActivity extends Activity {
    private static final int PICK_FILE = 701;
    private static final Set<String> PAGES = new HashSet<>(Arrays.asList(
            "bills", "bill", "quotes", "quote", "quote_document", "quote_logo",
            "catalog", "catalog_item", "imports", "import_template", "privacy",
            "privacy_cases", "privacy_case", "privacy_queue", "notifications", "operations"));
    private WebView web;
    private Button print;
    private ValueCallback<Uri[]> upload;

    static boolean supports(String path) {
        if (path == null || !path.startsWith("/?")) return false;
        Uri url = Uri.parse(NativeAlerts.ORIGIN + path);
        String page = url.getQueryParameter("p");
        return page != null && PAGES.contains(page);
    }

    @Override protected void onCreate(Bundle saved) {
        super.onCreate(saved);
        String path = getIntent().getStringExtra("path");
        if (!supports(path)) { finish(); return; }
        String cookie = getSharedPreferences("session", 0).getString("cookie", null);
        if (cookie == null && !"/?p=privacy".equals(path)) { finish(); return; }

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(Color.WHITE);
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            androidx.core.graphics.Insets safe = insets.getInsets(
                    WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.ime());
            view.setPadding(safe.left, safe.top, safe.right, safe.bottom);
            return insets;
        });
        LinearLayout bar = new LinearLayout(this);
        Button back = new Button(this);
        back.setText("Back");
        back.setOnClickListener(v -> onBackPressed());
        bar.addView(back);
        print = new Button(this);
        print.setText("Print / save PDF");
        print.setVisibility(View.GONE);
        print.setOnClickListener(v -> {
            PrintManager manager = getSystemService(PrintManager.class);
            manager.print("Azenta quotation", web.createPrintDocumentAdapter("Azenta quotation"), null);
        });
        bar.addView(print);
        root.addView(bar);

        web = new WebView(this);
        web.getSettings().setJavaScriptEnabled(true);
        web.getSettings().setAllowFileAccess(false);
        web.getSettings().setAllowContentAccess(false);
        web.getSettings().setUserAgentString(web.getSettings().getUserAgentString() + " AzentaBusiness/1");
        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri target = request.getUrl();
                String scheme = target.getScheme();
                if (request.isForMainFrame() && request.hasGesture() && ("tel".equals(scheme) || "mailto".equals(scheme))) {
                    try { startActivity(new Intent("tel".equals(scheme) ? Intent.ACTION_DIAL : Intent.ACTION_SENDTO, target)); }
                    catch (ActivityNotFoundException ignored) { Toast.makeText(BusinessActivity.this, "No app can open this contact.", Toast.LENGTH_SHORT).show(); }
                    return true;
                }
                if (!sameOrigin(target) || !"/".equals(target.getPath())) return true;
                String page = target.getQueryParameter("p");
                if (page == null || !PAGES.contains(page)) return true;
                if ("import_template".equals(page) && cookie != null) {
                    DownloadManager.Request download = new DownloadManager.Request(target)
                            .addRequestHeader("Cookie", cookie)
                            .setTitle("Azenta accounting import template")
                            .setDestinationInExternalFilesDir(BusinessActivity.this, Environment.DIRECTORY_DOWNLOADS, "azenta-accounting-template.csv")
                            .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                    try { getSystemService(DownloadManager.class).enqueue(download); }
                    catch (RuntimeException ignored) { Toast.makeText(BusinessActivity.this, "Template download is unavailable.", Toast.LENGTH_SHORT).show(); }
                    return true;
                }
                return false;
            }

            @Override public WebResourceResponse shouldInterceptRequest(WebView view, WebResourceRequest request) {
                if (sameOrigin(request.getUrl())) return null;
                return new WebResourceResponse("text/plain", "UTF-8", new ByteArrayInputStream(new byte[0]));
            }

            @Override public void onPageFinished(WebView view, String url) {
                Uri page = Uri.parse(url);
                boolean quote = sameOrigin(page) && "quote_document".equals(page.getQueryParameter("p"));
                print.setVisibility(quote ? View.VISIBLE : View.GONE);
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (upload != null) upload.onReceiveValue(null);
                upload = callback;
                try {
                    startActivityForResult(params.createIntent(), PICK_FILE);
                    return true;
                } catch (ActivityNotFoundException ignored) {
                    upload = null;
                    return false;
                }
            }
        });
        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptThirdPartyCookies(web, false);
        root.addView(web, new LinearLayout.LayoutParams(-1, 0, 1));
        setContentView(root);
        String session = cookie != null ? cookie : "azenta=; Max-Age=0";
        cookies.setCookie(NativeAlerts.ORIGIN, session + "; Path=/; Secure; HttpOnly; SameSite=Lax", accepted -> {
            if (!isFinishing() && !isDestroyed()) web.loadUrl(NativeAlerts.ORIGIN + path);
        });
    }

    private static boolean sameOrigin(Uri url) {
        return "https".equals(url.getScheme()) && "azenta.ashki.in".equals(url.getHost())
                && url.getUserInfo() == null && (url.getPort() == -1 || url.getPort() == 443);
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == PICK_FILE && upload != null) {
            upload.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(resultCode, data));
            upload = null;
        }
    }

    @Override public void onBackPressed() {
        if (web != null && web.canGoBack()) web.goBack();
        else super.onBackPressed();
    }

    @Override protected void onDestroy() {
        if (upload != null) upload.onReceiveValue(null);
        if (web != null) web.destroy();
        super.onDestroy();
    }
}
