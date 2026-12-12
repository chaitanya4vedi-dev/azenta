package in.ashki.azenta;

import android.app.Activity;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.graphics.Matrix;
import android.graphics.pdf.PdfRenderer;
import android.os.Bundle;
import android.os.ParcelFileDescriptor;
import android.view.GestureDetector;
import android.view.Gravity;
import android.view.MotionEvent;
import android.view.ScaleGestureDetector;
import android.widget.Button;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.TextView;

import androidx.core.view.ViewCompat;
import androidx.core.view.WindowInsetsCompat;

import java.io.File;
import java.io.IOException;
import java.nio.charset.StandardCharsets;
import java.security.MessageDigest;
import java.security.NoSuchAlgorithmException;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public final class QuotationPreviewActivity extends Activity {
    private final ExecutorService renderer = Executors.newSingleThreadExecutor();
    private File pdf;
    private PageImage image;
    private TextView status;
    private Button previous, next;
    private int page, count;

    static Intent intent(Context context, File pdf, String session) {
        return new Intent(context, QuotationPreviewActivity.class)
                .putExtra("pdf", pdf.getAbsolutePath())
                .putExtra("sessionDigest", sessionDigest(session));
    }

    private static byte[] sessionDigest(String session) {
        try {
            return MessageDigest.getInstance("SHA-256").digest(session.getBytes(StandardCharsets.UTF_8));
        } catch (NoSuchAlgorithmException unavailable) {
            throw new IllegalStateException(unavailable);
        }
    }

    @Override protected void onCreate(Bundle saved) {
        super.onCreate(saved);
        pdf = QuotationExport.restore(this, getIntent().getStringExtra("pdf"));
        String session = getSharedPreferences("session", 0).getString("cookie", null);
        byte[] allowed = getIntent().getByteArrayExtra("sessionDigest");
        if (pdf == null || session == null || allowed == null
                || !MessageDigest.isEqual(allowed, sessionDigest(session))) {
            finish();
            return;
        }

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(getColor(R.color.azenta_header));
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            var safe = insets.getInsets(WindowInsetsCompat.Type.systemBars());
            view.setPadding(safe.left, safe.top, safe.right, safe.bottom);
            return insets;
        });

        LinearLayout toolbar = new LinearLayout(this);
        toolbar.setPadding(dp(12), dp(4), dp(12), dp(4));
        toolbar.setGravity(Gravity.CENTER_VERTICAL);
        toolbar.addView(WorkspaceIcon.toolbarButton(this, "back", "Close PDF preview", this::finish),
                new LinearLayout.LayoutParams(dp(48), dp(48)));
        TextView title = new TextView(this);
        title.setText(pdf.getName().replaceFirst("\\.pdf$", ""));
        title.setTextSize(18);
        title.setTextColor(Color.WHITE);
        title.setTypeface(getResources().getFont(R.font.manrope));
        title.setPaddingRelative(dp(10), 0, 0, 0);
        toolbar.addView(title, new LinearLayout.LayoutParams(0, -2, 1));
        root.addView(toolbar);

        image = new PageImage();
        root.addView(image, new LinearLayout.LayoutParams(-1, 0, 1));
        LinearLayout controls = new LinearLayout(this);
        controls.setGravity(Gravity.CENTER_VERTICAL);
        controls.setPadding(dp(12), dp(6), dp(12), dp(6));
        previous = new Button(this);
        previous.setText("Previous");
        previous.setOnClickListener(view -> render(page - 1));
        controls.addView(previous, new LinearLayout.LayoutParams(-2, dp(48)));
        status = new TextView(this);
        status.setGravity(Gravity.CENTER);
        status.setTextColor(Color.WHITE);
        status.setTypeface(getResources().getFont(R.font.manrope));
        status.setAccessibilityLiveRegion(TextView.ACCESSIBILITY_LIVE_REGION_POLITE);
        controls.addView(status, new LinearLayout.LayoutParams(0, -2, 1));
        next = new Button(this);
        next.setText("Next");
        next.setOnClickListener(view -> render(page + 1));
        controls.addView(next, new LinearLayout.LayoutParams(-2, dp(48)));
        root.addView(controls);
        setContentView(root);
        render(saved == null ? 0 : saved.getInt("pdfPage"));
    }

    private void render(int requested) {
        previous.setEnabled(false);
        next.setEnabled(false);
        status.setText("Loading page…");
        renderer.execute(() -> {
            try (PdfRenderer document = openPdf()) {
                int total = document.getPageCount();
                int index = Math.max(0, Math.min(requested, total - 1));
                try (PdfRenderer.Page sheet = document.openPage(index)) {
                    float factor = 1800f / Math.max(sheet.getWidth(), sheet.getHeight());
                    Bitmap bitmap = Bitmap.createBitmap(Math.round(sheet.getWidth() * factor),
                            Math.round(sheet.getHeight() * factor), Bitmap.Config.ARGB_8888);
                    bitmap.eraseColor(Color.WHITE);
                    sheet.render(bitmap, null, null, PdfRenderer.Page.RENDER_MODE_FOR_DISPLAY);
                    runOnUiThread(() -> showPage(bitmap, index, total));
                }
            } catch (IOException | RuntimeException failure) {
                runOnUiThread(() -> {
                    if (!isDestroyed() && !isFinishing()) status.setText("Unable to open this page");
                });
            }
        });
    }

    private PdfRenderer openPdf() throws IOException {
        ParcelFileDescriptor file = ParcelFileDescriptor.open(pdf, ParcelFileDescriptor.MODE_READ_ONLY);
        try {
            return new PdfRenderer(file);
        } catch (IOException | RuntimeException failure) {
            file.close();
            throw failure;
        }
    }

    private void showPage(Bitmap bitmap, int index, int total) {
        if (isDestroyed() || isFinishing()) {
            bitmap.recycle();
            return;
        }
        page = index;
        count = total;
        image.setPage(bitmap);
        image.setContentDescription("PDF, page " + (page + 1) + " of " + count);
        status.setText((page + 1) + " / " + count);
        previous.setEnabled(page > 0);
        next.setEnabled(page + 1 < count);
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        state.putInt("pdfPage", page);
        super.onSaveInstanceState(state);
    }

    @Override protected void onDestroy() {
        renderer.shutdownNow();
        super.onDestroy();
    }

    private int dp(int size) { return Math.round(size * getResources().getDisplayMetrics().density); }

    private final class PageImage extends ImageView {
        private final Matrix transform = new Matrix();
        private final ScaleGestureDetector pinch;
        private final GestureDetector drag;
        private Bitmap bitmap;
        private float fit, zoom, x, y;

        PageImage() {
            super(QuotationPreviewActivity.this);
            setBackgroundColor(Color.rgb(36, 55, 59));
            setScaleType(ScaleType.MATRIX);
            setFocusable(true);
            pinch = new ScaleGestureDetector(getContext(), new ScaleGestureDetector.SimpleOnScaleGestureListener() {
                @Override public boolean onScale(ScaleGestureDetector detector) {
                    scaleAt(zoom * detector.getScaleFactor(), detector.getFocusX(), detector.getFocusY());
                    return true;
                }
            });
            drag = new GestureDetector(getContext(), new GestureDetector.SimpleOnGestureListener() {
                @Override public boolean onDown(MotionEvent event) { return true; }
                @Override public boolean onDoubleTap(MotionEvent event) {
                    scaleAt(zoom > 1 ? 1 : 2.5f, event.getX(), event.getY());
                    return true;
                }
                @Override public boolean onScroll(MotionEvent start, MotionEvent current, float dx, float dy) {
                    if (bitmap == null || pinch.isInProgress() || current.getPointerCount() > 1) return false;
                    x -= dx;
                    y -= dy;
                    position();
                    return true;
                }
            });
        }

        void setPage(Bitmap pageBitmap) {
            bitmap = pageBitmap;
            setImageBitmap(bitmap);
            fitPage();
        }

        @Override protected void onSizeChanged(int width, int height, int oldWidth, int oldHeight) {
            super.onSizeChanged(width, height, oldWidth, oldHeight);
            fitPage();
        }

        private void fitPage() {
            if (bitmap == null || getWidth() <= dp(20) || getHeight() <= dp(20)) return;
            fit = Math.min((float) (getWidth() - dp(20)) / bitmap.getWidth(),
                    (float) (getHeight() - dp(20)) / bitmap.getHeight());
            zoom = 1;
            position();
        }

        private void scaleAt(float target, float focusX, float focusY) {
            if (bitmap == null || zoom == 0) return;
            float newZoom = Math.max(1, Math.min(target, 4));
            float ratio = newZoom / zoom;
            x = focusX - (focusX - x) * ratio;
            y = focusY - (focusY - y) * ratio;
            zoom = newZoom;
            position();
        }

        private void position() {
            float scale = fit * zoom;
            x = bounded(x, getWidth(), bitmap.getWidth() * scale);
            y = bounded(y, getHeight(), bitmap.getHeight() * scale);
            transform.setScale(scale, scale);
            transform.postTranslate(x, y);
            setImageMatrix(transform);
        }

        private float bounded(float offset, int window, float content) {
            if (content <= window) return (window - content) / 2;
            return Math.min(0, Math.max(window - content, offset));
        }

        @Override public boolean onTouchEvent(MotionEvent event) {
            pinch.onTouchEvent(event);
            drag.onTouchEvent(event);
            return true;
        }
    }
}
