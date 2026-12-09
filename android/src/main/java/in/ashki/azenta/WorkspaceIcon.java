package in.ashki.azenta;

import android.content.Context;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Paint;
import android.graphics.Path;
import android.view.Gravity;
import android.view.View;
import android.widget.FrameLayout;

final class WorkspaceIcon extends View {
    private final Paint paint = new Paint(Paint.ANTI_ALIAS_FLAG);
    private final String symbol;

    WorkspaceIcon(Context context, String symbol, int color) {
        super(context);
        this.symbol = symbol;
        paint.setColor(color);
        paint.setStyle(Paint.Style.STROKE);
        paint.setStrokeWidth(1.65f);
        paint.setStrokeCap(Paint.Cap.ROUND);
        paint.setStrokeJoin(Paint.Join.ROUND);
        setImportantForAccessibility(IMPORTANT_FOR_ACCESSIBILITY_NO);
    }

    static FrameLayout toolbarButton(Context context, String symbol, String label, Runnable action) {
        FrameLayout button = new FrameLayout(context) {
            @Override public CharSequence getAccessibilityClassName() {
                return android.widget.Button.class.getName();
            }
        };
        button.setContentDescription(label);
        button.setFocusable(true);
        button.setBackgroundResource(R.drawable.toolbar_button);
        int size = Math.round(22 * context.getResources().getDisplayMetrics().density);
        button.addView(new WorkspaceIcon(context, symbol, Color.WHITE),
                new FrameLayout.LayoutParams(size, size, Gravity.CENTER));
        button.setOnClickListener(view -> action.run());
        return button;
    }

    @Override protected void onDraw(Canvas canvas) {
        super.onDraw(canvas);
        float unit = Math.min(getWidth(), getHeight()) / 24f;
        canvas.save();
        canvas.translate((getWidth() - unit * 24) / 2, (getHeight() - unit * 24) / 2);
        canvas.scale(unit, unit);
        switch (symbol) {
            case "home" -> {
                line(canvas, 3, 10, 12, 3, 21, 10);
                line(canvas, 5, 9, 5, 21, 10, 21, 10, 15, 14, 15, 14, 21, 19, 21, 19, 9);
            }
            case "objectives" -> {
                canvas.drawCircle(12, 12, 8.5f, paint);
                canvas.drawCircle(12, 12, 4.5f, paint);
                canvas.drawCircle(12, 12, .65f, paint);
            }
            case "tasks" -> {
                canvas.drawRect(5, 4, 19, 21, paint);
                line(canvas, 8, 12, 11, 15, 16, 9);
            }
            case "chat" -> line(canvas, 3, 5, 21, 5, 21, 17, 10, 17, 5, 21, 5, 17, 3, 17, 3, 5);
            case "inbox" -> {
                line(canvas, 3, 15, 7, 5, 17, 5, 21, 15, 21, 20, 3, 20, 3, 15,
                        9, 15, 10, 17, 14, 17, 15, 15, 21, 15);
            }
            case "back" -> {
                if (getLayoutDirection() == LAYOUT_DIRECTION_RTL) { canvas.translate(24, 0); canvas.scale(-1, 1); }
                line(canvas, 11, 5, 4, 12, 11, 19);
                line(canvas, 4, 12, 20, 12);
            }
            case "next" -> line(canvas, 9, 5, 16, 12, 9, 19);
            case "search" -> {
                canvas.drawCircle(10, 10, 6, paint);
                line(canvas, 14.5f, 14.5f, 21, 21);
            }
            case "refresh" -> {
                canvas.drawArc(4, 4, 20, 20, 25, 295, false, paint);
                line(canvas, 19, 3, 19, 8, 14, 8);
            }
            case "menu" -> {
                line(canvas, 4, 6, 20, 6);
                line(canvas, 4, 12, 20, 12);
                line(canvas, 4, 18, 20, 18);
            }
            case "calendar" -> {
                canvas.drawRoundRect(4, 5, 20, 21, 2, 2, paint);
                line(canvas, 8, 3, 8, 8);
                line(canvas, 16, 3, 16, 8);
                line(canvas, 4, 10, 20, 10);
            }
            case "print" -> {
                line(canvas, 7, 8, 7, 3, 17, 3, 17, 8);
                line(canvas, 7, 17, 3, 17, 3, 8, 21, 8, 21, 17, 17, 17);
                canvas.drawRect(7, 13, 17, 21, paint);
                line(canvas, 17, 10.5f, 18, 10.5f);
            }
        }
        canvas.restore();
    }

    private void line(Canvas canvas, float... points) {
        Path path = new Path();
        path.moveTo(points[0], points[1]);
        for (int i = 2; i < points.length; i += 2) path.lineTo(points[i], points[i + 1]);
        canvas.drawPath(path, paint);
    }
}
