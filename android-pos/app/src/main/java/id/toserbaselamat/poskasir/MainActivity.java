package id.toserbaselamat.poskasir;

import android.Manifest;
import android.annotation.SuppressLint;
import android.content.pm.PackageManager;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.os.Build;
import android.os.Bundle;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.PermissionRequest;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.PopupMenu;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.OnBackPressedCallback;
import androidx.annotation.NonNull;
import androidx.appcompat.app.AlertDialog;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.app.ActivityCompat;
import androidx.core.content.ContextCompat;

import java.util.ArrayList;
import java.util.List;

public class MainActivity extends AppCompatActivity {
    private static final int PERMISSION_REQUEST_CODE = 1001;
    private WebView webView;
    private EscPosPrinterBridge printerBridge;
    private int currentZoomPercent = 100;
    private boolean menuCollapsed = false;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        FrameLayout root = new FrameLayout(this);
        root.setLayoutParams(new ViewGroup.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT
        ));

        webView = new WebView(this);
        root.addView(webView, new FrameLayout.LayoutParams(
            FrameLayout.LayoutParams.MATCH_PARENT,
            FrameLayout.LayoutParams.MATCH_PARENT
        ));

        printerBridge = new EscPosPrinterBridge(this, webView);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        settings.setMediaPlaybackRequiresUserGesture(false);
        settings.setUseWideViewPort(true);
        settings.setLoadWithOverviewMode(true);
        settings.setSupportZoom(true);
        settings.setBuiltInZoomControls(true);
        settings.setDisplayZoomControls(false);
        settings.setUserAgentString(settings.getUserAgentString() + " SM-POS-Android/1.0");

        webView.addJavascriptInterface(printerBridge, "androidPOS");

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                printerBridge.syncSettingsToWebView();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request != null && request.isForMainFrame()) {
                    String desc = error != null && error.getDescription() != null
                        ? error.getDescription().toString()
                        : "Koneksi gagal";
                    showErrorPage(request.getUrl().toString(), desc);
                }
            }

            @Override
            public void onReceivedError(WebView view, int errorCode, String description, String failingUrl) {
                if (Build.VERSION.SDK_INT < Build.VERSION_CODES.M) {
                    showErrorPage(failingUrl, description);
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onPermissionRequest(final PermissionRequest request) {
                runOnUiThread(() -> request.grant(request.getResources()));
            }
        });

        // Compact floating View | Settings pill in top-left corner
        LinearLayout topBar = createTopMenuBar();
        FrameLayout.LayoutParams barParams = new FrameLayout.LayoutParams(
            FrameLayout.LayoutParams.WRAP_CONTENT,
            FrameLayout.LayoutParams.WRAP_CONTENT
        );
        barParams.gravity = Gravity.TOP | Gravity.START;
        int margin = dp(6);
        barParams.setMargins(margin, margin, margin, margin);
        root.addView(topBar, barParams);

        setContentView(root);

        requestRuntimePermissions();
        printerBridge.ensurePrinterReady();
        webView.loadUrl(printerBridge.getServerUrl());

        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                if (webView.canGoBack()) {
                    webView.goBack();
                } else {
                    new AlertDialog.Builder(MainActivity.this)
                        .setTitle("Keluar SM POS Kasir?")
                        .setMessage("Pastikan shift kasir sudah ditutup atau transaksi selesai.")
                        .setPositiveButton("Keluar", (d, w) -> finish())
                        .setNegativeButton("Batal", null)
                        .show();
                }
            }
        });
    }

    private LinearLayout createTopMenuBar() {
        LinearLayout bar = new LinearLayout(this);
        bar.setOrientation(LinearLayout.HORIZONTAL);
        bar.setGravity(Gravity.CENTER_VERTICAL);

        GradientDrawable bg = new GradientDrawable();
        bg.setColor(Color.parseColor("#E6FFFFFF"));
        bg.setCornerRadius(dp(6));
        bg.setStroke(dp(1), Color.parseColor("#CBD5E1"));
        bar.setBackground(bg);
        bar.setElevation(dp(4));
        bar.setPadding(dp(4), dp(2), dp(4), dp(2));

        final TextView toggleBtn = createMenuChip("☰");
        toggleBtn.setTypeface(null, Typeface.BOLD);

        final TextView viewBtn = createMenuChip("View");
        viewBtn.setOnClickListener(this::showViewMenu);

        final TextView settingsBtn = createMenuChip("Settings");
        settingsBtn.setOnClickListener(v -> printerBridge.openPrinterSettings());

        toggleBtn.setOnClickListener(v -> {
            menuCollapsed = !menuCollapsed;
            viewBtn.setVisibility(menuCollapsed ? View.GONE : View.VISIBLE);
            settingsBtn.setVisibility(menuCollapsed ? View.GONE : View.VISIBLE);
        });

        LinearLayout.LayoutParams wrapParams = new LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.WRAP_CONTENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        );
        bar.addView(toggleBtn, wrapParams);
        bar.addView(viewBtn, new LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.WRAP_CONTENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        ));
        bar.addView(settingsBtn, new LinearLayout.LayoutParams(
            LinearLayout.LayoutParams.WRAP_CONTENT,
            LinearLayout.LayoutParams.WRAP_CONTENT
        ));
        return bar;
    }

    private TextView createMenuChip(String label) {
        TextView tv = new TextView(this);
        tv.setText(label);
        tv.setTextSize(12f);
        tv.setTextColor(Color.parseColor("#1E293B"));
        tv.setPadding(dp(8), dp(4), dp(8), dp(4));
        return tv;
    }

    private void showViewMenu(View anchor) {
        PopupMenu popup = new PopupMenu(this, anchor);
        popup.getMenu().add(0, 1, 0, "Reload (Muat Ulang)");
        popup.getMenu().add(0, 2, 1, "Force Reload (Bersihkan Cache)");
        popup.getMenu().add(0, 3, 2, "Zoom In (+10%)");
        popup.getMenu().add(0, 4, 3, "Zoom Out (-10%)");
        popup.getMenu().add(0, 5, 4, "Reset Zoom (100%)");
        popup.setOnMenuItemClickListener(item -> {
            switch (item.getItemId()) {
                case 1:
                    webView.loadUrl(printerBridge.getServerUrl());
                    return true;
                case 2:
                    webView.clearCache(true);
                    webView.loadUrl(printerBridge.getServerUrl());
                    Toast.makeText(this, "Cache dibersihkan & dimuat ulang", Toast.LENGTH_SHORT).show();
                    return true;
                case 3:
                    currentZoomPercent = Math.min(200, currentZoomPercent + 10);
                    webView.getSettings().setTextZoom(currentZoomPercent);
                    return true;
                case 4:
                    currentZoomPercent = Math.max(60, currentZoomPercent - 10);
                    webView.getSettings().setTextZoom(currentZoomPercent);
                    return true;
                case 5:
                    currentZoomPercent = 100;
                    webView.getSettings().setTextZoom(100);
                    return true;
                default:
                    return false;
            }
        });
        popup.show();
    }

    private void showErrorPage(String failingUrl, String reason) {
        String safeUrl = failingUrl != null ? failingUrl.replace("<", "&lt;") : printerBridge.getServerUrl();
        String safeReason = reason != null ? reason.replace("<", "&lt;") : "Tidak dapat terhubung ke server";
        String html = "<!DOCTYPE html><html><head><meta name='viewport' content='width=device-width,initial-scale=1'>"
            + "<style>"
            + "body{font-family:sans-serif;background:#f1f5f9;color:#0f172a;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:24px;box-sizing:border-box;}"
            + ".card{background:#fff;border-radius:16px;padding:28px;max-width:440px;width:100%;box-shadow:0 10px 25px rgba(0,0,0,.08);text-align:center;}"
            + "h2{margin:0 0 8px;font-size:20px;color:#0f172a;}"
            + "p{margin:6px 0;font-size:14px;color:#475569;word-break:break-word;}"
            + ".url{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px;font-family:monospace;font-size:13px;margin:12px 0;}"
            + ".actions{display:flex;gap:10px;margin-top:20px;justify-content:center;flex-wrap:wrap;}"
            + "button{border:none;border-radius:10px;padding:12px 18px;font-size:14px;font-weight:600;cursor:pointer;}"
            + ".primary{background:#059669;color:#fff;}"
            + ".secondary{background:#e2e8f0;color:#1e293b;}"
            + "</style></head><body><div class='card'>"
            + "<h2>Koneksi Terputus / URL Tidak Dapat Diakses</h2>"
            + "<p>Gagal memuat URL POS. Periksa koneksi jaringan atau sesuaikan alamat URL di menu <b>Settings</b>.</p>"
            + "<div class='url'>" + safeUrl + "</div>"
            + "<p style='font-size:12px;color:#94a3b8;'>Detail: " + safeReason + "</p>"
            + "<div class='actions'>"
            + "<button class='primary' onclick='window.androidPOS.openPrinterSettings()'>Buka Settings (URL &amp; Printer)</button>"
            + "<button class='secondary' onclick='window.location.href=\"" + safeUrl + "\"'>Coba Lagi</button>"
            + "</div></div></body></html>";
        webView.loadDataWithBaseURL(null, html, "text/html", "UTF-8", null);
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (printerBridge != null) {
            printerBridge.ensurePrinterReady();
        }
    }

    @Override
    protected void onDestroy() {
        if (printerBridge != null) {
            printerBridge.onDestroy();
        }
        super.onDestroy();
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) {
            getWindow().getDecorView().setSystemUiVisibility(
                View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY
                    | View.SYSTEM_UI_FLAG_LAYOUT_STABLE
                    | View.SYSTEM_UI_FLAG_LAYOUT_FULLSCREEN
                    | View.SYSTEM_UI_FLAG_FULLSCREEN
            );
        }
    }

    private void requestRuntimePermissions() {
        List<String> needed = new ArrayList<>();
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            needed.add(Manifest.permission.CAMERA);
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_CONNECT) != PackageManager.PERMISSION_GRANTED) {
                needed.add(Manifest.permission.BLUETOOTH_CONNECT);
            }
            if (ContextCompat.checkSelfPermission(this, Manifest.permission.BLUETOOTH_SCAN) != PackageManager.PERMISSION_GRANTED) {
                needed.add(Manifest.permission.BLUETOOTH_SCAN);
            }
        }
        if (!needed.isEmpty()) {
            ActivityCompat.requestPermissions(this, needed.toArray(new String[0]), PERMISSION_REQUEST_CODE);
        }
    }

    @Override
    public void onRequestPermissionsResult(int requestCode, @NonNull String[] permissions, @NonNull int[] grantResults) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults);
    }
}
