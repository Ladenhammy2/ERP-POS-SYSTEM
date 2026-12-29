package com.sehacore.app;

import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.os.SystemClock;
import android.view.ViewGroup;
import android.webkit.WebView;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;
import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {

    private static final int PROGRESS_POLL_MS = 150;
    private static final long REFRESH_TIMEOUT_MS = 15000;

    @Override
    public void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        installPullToRefresh();
    }

    // Android's WebView has no built-in pull-to-refresh: reparent the
    // bridge webview into a SwipeRefreshLayout so a downward pull at
    // scroll-top reloads the page (the SPA re-fetches all data on mount).
    private void installPullToRefresh() {
        WebView webView = getBridge() != null ? getBridge().getWebView() : null;
        if (webView == null || !(webView.getParent() instanceof ViewGroup)) {
            return;
        }
        ViewGroup parent = (ViewGroup) webView.getParent();

        PullZoneRefreshLayout swipe = new PullZoneRefreshLayout(this);
        swipe.setColorSchemeColors(0xFF4F46E5);

        int index = parent.indexOfChild(webView);
        ViewGroup.LayoutParams lp = webView.getLayoutParams();
        parent.removeViewAt(index);
        swipe.addView(
            webView,
            new ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        );
        parent.addView(swipe, index, lp);

        // Edge-to-edge (targetSdk 35+): the OS forces content under the
        // status and nav bars and StatusBar.setOverlaysWebView(false) can no
        // longer opt out — pad the container so WebView content always sits
        // inside the system bars. The exposed strips show this view's
        // background, matched to the white status bar set in main.jsx.
        ViewCompat.setOnApplyWindowInsetsListener(swipe, (v, insets) -> {
            int top = insets.getInsets(WindowInsetsCompat.Type.statusBars()).top;
            int bottom = insets.getInsets(WindowInsetsCompat.Type.navigationBars()).bottom;
            swipe.setPadding(0, top, 0, bottom);
            swipe.setBackgroundColor(0xFFFFFFFF);
            if (top > 0) {
                int travel = (int) (64 * getResources().getDisplayMetrics().density);
                swipe.setProgressViewOffset(false, top, top + travel);
            }
            return insets;
        });

        Handler handler = new Handler(Looper.getMainLooper());
        swipe.setOnRefreshListener(() -> {
            webView.reload();
            watchProgress(webView, swipe, handler, SystemClock.uptimeMillis() + REFRESH_TIMEOUT_MS);
        });
    }

    // Keep the spinner until the reload actually finishes. We can't hook
    // onPageFinished without clobbering the bridge's WebViewClient, so
    // poll getProgress() with a hard timeout so it can never stick.
    private void watchProgress(WebView webView, SwipeRefreshLayout swipe, Handler handler, long deadline) {
        handler.postDelayed(() -> {
            if (webView.getProgress() >= 100 || SystemClock.uptimeMillis() >= deadline) {
                swipe.setRefreshing(false);
            } else {
                watchProgress(webView, swipe, handler, deadline);
            }
        }, PROGRESS_POLL_MS);
    }
}
