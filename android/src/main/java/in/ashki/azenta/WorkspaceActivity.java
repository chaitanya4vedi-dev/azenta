package in.ashki.azenta;

import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.view.View;
import android.webkit.*;
import android.widget.*;
import android.os.Build;
import java.util.UUID;

public final class WorkspaceActivity extends Activity {
    private static final String HOME = "https://azenta.ashki.in/";
    private static final int PICK_FILE = 14;
    private WebView browser;
    private LinearLayout root;
    private Button retry;
    private ValueCallback<Uri[]> files;

    private boolean trusted(Uri uri) {
        return "https".equals(uri.getScheme()) && "azenta.ashki.in".equals(uri.getHost())
            && (uri.getPort() == -1 || uri.getPort() == 443) && uri.getUserInfo() == null;
    }

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        try {
            NativeAlerts.schedule(this);
        } catch (IllegalStateException | SecurityException e) {
            android.util.Log.w("Azenta", "Background notification scheduling unavailable", e);
        }
        if (Build.VERSION.SDK_INT >= 33 && !getPreferences(0).getBoolean("asked",false)) {
            getPreferences(0).edit().putBoolean("asked",true).apply();
            requestPermissions(new String[]{"android.permission.POST_NOTIFICATIONS"},9);
        }
        Updates.check(this);
        root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(Color.rgb(237,242,240));
        root.setOnApplyWindowInsetsListener((v, i) -> {
            v.setPadding(i.getSystemWindowInsetLeft(), i.getSystemWindowInsetTop(),
                i.getSystemWindowInsetRight(), i.getSystemWindowInsetBottom());
            return i;
        });
        retry = new Button(this);
        retry.setText("Workspace unavailable · Retry connection");
        retry.setVisibility(View.GONE);
        retry.setOnClickListener(v -> browser.loadUrl(HOME));
        root.addView(retry);
        browser = new WebView(this);
        root.addView(browser, new LinearLayout.LayoutParams(-1, 0, 1));
        setContentView(root);
        WebSettings settings = browser.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(false);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);
        CookieManager.getInstance().setAcceptThirdPartyCookies(browser, false);
        browser.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView v, WebResourceRequest req) {
                Uri uri = req.getUrl();
                if (trusted(uri)) return false;
                if (req.isForMainFrame() && "https".equals(uri.getScheme())) {
                    try { startActivity(new Intent(Intent.ACTION_VIEW, uri)); }
                    catch (ActivityNotFoundException e) { toast("No app can open this meeting link."); }
                }
                return true;
            }
            @Override public void onPageFinished(WebView v, String url) {
                if (trusted(Uri.parse(url))) {
                    CookieManager.getInstance().flush();
                    NativeAlerts.refreshAsync(WorkspaceActivity.this);
                }
            }
            @Override public void onPageStarted(WebView v, String url, android.graphics.Bitmap icon) {
                retry.setVisibility(View.GONE);
            }
            @Override public void onReceivedError(WebView v, WebResourceRequest req, WebResourceError e) {
                if (req.isForMainFrame()) retry.setVisibility(View.VISIBLE);
            }
        });
        browser.setWebChromeClient(new WebChromeClient() {
            @Override public boolean onShowFileChooser(WebView v, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (files != null) files.onReceiveValue(null);
                files = callback;
                Intent pick = new Intent(Intent.ACTION_OPEN_DOCUMENT).setType("*/*").addCategory(Intent.CATEGORY_OPENABLE);
                try { startActivityForResult(pick, PICK_FILE); }
                catch (ActivityNotFoundException e) { files.onReceiveValue(null); files=null; toast("No document picker available."); }
                return true;
            }
        });
        browser.setDownloadListener((url, agent, disposition, mime, size) -> {
            Uri uri = Uri.parse(url);
            if (!trusted(uri)) return;
            String name = URLUtil.guessFileName(url, disposition, mime).replaceAll("[^a-zA-Z0-9._ -]", "_");
            DownloadManager.Request request = new DownloadManager.Request(uri);
            String cookie = CookieManager.getInstance().getCookie(HOME);
            if (cookie != null) request.addRequestHeader("Cookie", cookie);
            request.setTitle(name).setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, UUID.randomUUID()+"-"+name)
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
            try { ((DownloadManager)getSystemService(Context.DOWNLOAD_SERVICE)).enqueue(request); toast("Downloading "+name); }
            catch (RuntimeException e) { toast("Download unavailable."); }
        });
        if (state == null || browser.restoreState(state) == null) {
            String path=getIntent().getStringExtra("destination");
            browser.loadUrl(path != null && path.startsWith("/?p=") ? HOME+path.substring(1) : HOME);
        }
    }

    @Override protected void onActivityResult(int request, int result, Intent data) {
        super.onActivityResult(request, result, data);
        if (request == PICK_FILE && files != null) {
            Uri uri = result == RESULT_OK && data != null ? data.getData() : null;
            files.onReceiveValue(uri != null && "content".equals(uri.getScheme()) ? new Uri[]{uri} : null);
            files = null;
        }
    }
    @Override public void onBackPressed() { if (browser.canGoBack()) browser.goBack(); else super.onBackPressed(); }
    @Override protected void onSaveInstanceState(Bundle state) { super.onSaveInstanceState(state); browser.saveState(state); }
    @Override protected void onDestroy() { if (files != null) files.onReceiveValue(null); browser.destroy(); super.onDestroy(); }
    private void toast(String message) { Toast.makeText(this, message, Toast.LENGTH_SHORT).show(); }
}

