package com.sehacore.app;

import android.content.Context;
import android.util.AttributeSet;
import android.view.MotionEvent;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

/**
 * SwipeRefreshLayout that only arms the pull gesture for touches that begin
 * inside the top band of the screen.
 *
 * The app scrolls inside inner containers (overflow-y divs), so the WebView
 * always reports canScrollVertically(-1) == false — a stock
 * SwipeRefreshLayout therefore treats EVERY downward swipe as a
 * scroll-top pull and hijacks normal scroll-backs. Gating on where the
 * gesture STARTED restores normal scrolling everywhere except an explicit
 * pull from the top.
 */
public class PullZoneRefreshLayout extends SwipeRefreshLayout {

    /** Height of the pull zone — roughly the app header area. */
    private static final float PULL_ZONE_DP = 100f;

    private final float pullZonePx;
    private boolean armed;

    public PullZoneRefreshLayout(Context context) {
        super(context);
        pullZonePx = PULL_ZONE_DP * getResources().getDisplayMetrics().density;
    }

    public PullZoneRefreshLayout(Context context, AttributeSet attrs) {
        super(context, attrs);
        pullZonePx = PULL_ZONE_DP * getResources().getDisplayMetrics().density;
    }

    @Override
    public boolean onInterceptTouchEvent(MotionEvent ev) {
        if (ev.getActionMasked() == MotionEvent.ACTION_DOWN) {
            int[] loc = new int[2];
            getLocationOnScreen(loc);
            armed = ev.getRawY() - loc[1] <= pullZonePx;
        }
        return armed && super.onInterceptTouchEvent(ev);
    }
}
