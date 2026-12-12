package in.ashki.azenta;

import android.Manifest;
import android.app.*;
import android.os.*;
import android.content.*;
import android.content.pm.PackageManager;
import android.database.Cursor;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.provider.OpenableColumns;
import android.text.InputType;
import android.view.*;
import android.view.inputmethod.InputMethodManager;
import android.widget.*;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;
import org.json.*;
import java.io.*;
import java.net.*;
import java.nio.charset.StandardCharsets;
import java.time.*;
import java.time.format.DateTimeFormatter;
import java.time.format.FormatStyle;
import java.util.*;
import java.util.concurrent.*;
import java.util.function.Consumer;
import java.util.function.IntConsumer;

public final class WorkspaceActivity extends Activity {
    private static final int INK=0xff152d33, MUTED=0xff415b5e, GREEN=0xff16675a, FOREST=0xff102d33,
        CANVAS=0xfff1f6f3, WHITE=0xffffffff, LINE=0xffd5e2db, PALE=0xffe1f1e7, GOLD=0xffa87525;
    private static final int HIGHLIGHT=0xffd9f39b;
    private final ExecutorService io=Executors.newSingleThreadExecutor();
    private final ExecutorService lookup=Executors.newSingleThreadExecutor();
    private final Handler handler=new Handler(Looper.getMainLooper());
    private boolean resumed;
    private Typeface manrope;
    private String currentView="home", authMode="login";
    private int objectiveId, chatPeer, discussionTaskId, meetingFocusId;
    private String discussionReturnView;
    private String taskFilter="Open";
    private String taskSearch="";
    private final Map<String,Integer> listPages = new HashMap<>();
    private final Map<String,Integer> listSizes = new HashMap<>();
    private boolean unreadOnly, showPastMeetings;
    private String inboxCategory = "";
    private Intent pendingInstaller;
    private AlertDialog updateDialog;
    private boolean updateDownloading;
    private static final int ALLOW_INSTALL = 702;
    private JSONObject currentData;
    private LinearLayout root,toolbar,bottom,body;
    private FrameLayout toolbarInbox, toolbarSearch, bottomRegion;
    private View toolbarBack;
    private TextView inboxBadge;
    private long latestActivity = -1;
    private int unreadActivity;
    private boolean keyboardVisible;
    private ScrollView scroll;
    private TextView toolbarTitle;
    private ProgressBar navigationProgress;
    private boolean navigating;
    private Future<?> pageRequest;
    private LinearLayout chatHeader, chatComposer, chatMessages;
    private Button earlierMessages;
    private final Map<Integer, String> chatDrafts = new HashMap<>();
    private final Map<Integer, PendingMessage> pendingMessages = new HashMap<>();
    private long firstMessage, lastMessage;
    private int chatGeneration;
    private boolean chatPageLoading;
    private boolean chatRefreshQueued;
    private Uri uploadUri;
    private Map<String,String> uploadFields;
    private int requestId;

    @Override public void onCreate(Bundle saved){
        super.onCreate(saved);
        if (saved != null) pendingInstaller = saved.getParcelable("pendingInstaller");
        try{manrope=getResources().getFont(R.font.manrope);}catch(RuntimeException ex){manrope=Typeface.create("sans-serif",Typeface.NORMAL);}
        WindowCompat.setDecorFitsSystemWindows(getWindow(), false);
        getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE);
        getWindow().setStatusBarColor(Color.TRANSPARENT);
        getWindow().setNavigationBarColor(FOREST);
        WindowCompat.getInsetsController(getWindow(), getWindow().getDecorView()).setAppearanceLightStatusBars(false);
        WindowCompat.getInsetsController(getWindow(), getWindow().getDecorView()).setAppearanceLightNavigationBars(false);
        buildFrame();
        try{NativeAlerts.schedule(this);}catch(RuntimeException ex){android.util.Log.w("Azenta","Notification scheduler unavailable",ex);}
        String destination = getIntent().getStringExtra("destination");
        if (BusinessActivity.supports(destination) || isUpdateDestination(destination)) {
            fetch("home", false);
            openDestination(destination);
        } else {
            currentView = destinationView(destination);
            fetch(currentView, false);
        }
    }

    private static final class PendingMessage {
        final String body;
        final String nonce = UUID.randomUUID().toString().replace("-", "");
        boolean sending;

        PendingMessage(String body) { this.body = body; }
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        if (pendingInstaller != null) state.putParcelable("pendingInstaller", pendingInstaller);
    }

    @Override protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        setIntent(intent);
        String destination = intent.getStringExtra("destination");
        if (destination != null) openDestination(destination);
    }
    private int dp(float n){return Math.round(n*getResources().getDisplayMetrics().density);}
    private GradientDrawable bg(int color){GradientDrawable d=new GradientDrawable();d.setColor(color);return d;}
    private LinearLayout col(){LinearLayout x=new LinearLayout(this);x.setOrientation(LinearLayout.VERTICAL);return x;}
    private LinearLayout row(){LinearLayout x=new LinearLayout(this);x.setOrientation(LinearLayout.HORIZONTAL);x.setGravity(Gravity.CENTER_VERTICAL);return x;}
    private LinearLayout.LayoutParams lp(int w,int h){return new LinearLayout.LayoutParams(w<0?w:dp(w),h<0?h:dp(h));}
    private void buildFrame() {
        root = col();
        root.setBackgroundColor(FOREST);
        View statusSpace = new View(this);
        statusSpace.setBackgroundColor(FOREST);
        root.addView(statusSpace, lp(-1, 0));

        toolbar = row();
        toolbar.setBackgroundColor(FOREST);
        toolbar.setPadding(dp(12), 0, dp(12), 0);
        root.addView(toolbar, lp(-1, 64));
        toolbarBack = WorkspaceIcon.toolbarButton(this, "back", "Back", this::onBackPressed);
        toolbarBack.setVisibility(View.GONE);
        toolbar.addView(toolbarBack, lp(48, 48));
        ImageView mark = new ImageView(this);
        mark.setImageResource(R.drawable.icon);
        LinearLayout.LayoutParams markParams = lp(28, 28);
        markParams.setMarginStart(dp(8));
        toolbar.addView(mark, markParams);
        toolbarTitle = txt("Azenta", 19, WHITE, true);
        toolbarTitle.setSingleLine();
        toolbarTitle.setEllipsize(android.text.TextUtils.TruncateAt.END);
        LinearLayout.LayoutParams titleParams = lp(0, -2);
        titleParams.weight = 1;
        titleParams.setMarginStart(dp(9));
        titleParams.setMarginEnd(dp(10));
        toolbar.addView(toolbarTitle, titleParams);
        toolbarSearch = WorkspaceIcon.toolbarButton(this, "search", "Search workspace", this::openWorkspaceSearch);
        toolbarSearch.setVisibility(View.GONE);
        toolbar.addView(toolbarSearch, lp(48, 48));
        toolbarInbox = WorkspaceIcon.toolbarButton(this, "inbox", "Open inbox", () -> open("inbox"));
        inboxBadge = txt("", 10, WHITE, true);
        inboxBadge.setGravity(Gravity.CENTER);
        inboxBadge.setPadding(dp(3), 0, dp(3), 0);
        inboxBadge.setBackground(bg(0xffb34d40));
        inboxBadge.setVisibility(View.GONE);
        FrameLayout.LayoutParams badge = new FrameLayout.LayoutParams(-2, dp(16), Gravity.TOP | Gravity.END);
        badge.setMargins(0, dp(3), dp(1), 0);
        toolbarInbox.addView(inboxBadge, badge);
        toolbarInbox.setVisibility(View.GONE);
        toolbar.addView(toolbarInbox, lp(48, 48));
        LinearLayout.LayoutParams menuParams = lp(48, 48);
        menuParams.setMarginStart(dp(3));
        toolbar.addView(WorkspaceIcon.toolbarButton(this, "menu", "Workspace menu", this::openMore), menuParams);
        navigationProgress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        navigationProgress.setIndeterminate(true);
        navigationProgress.setIndeterminateTintList(android.content.res.ColorStateList.valueOf(0xffc8f65f));
        navigationProgress.setVisibility(View.INVISIBLE);
        navigationProgress.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO);
        root.addView(navigationProgress, lp(-1, 2));

        chatHeader = col();
        chatHeader.setBackgroundColor(CANVAS);
        chatHeader.setPadding(dp(18), dp(15), dp(18), 0);
        chatHeader.setVisibility(View.GONE);
        root.addView(chatHeader, lp(-1, -2));
        scroll = new ScrollView(this);
        scroll.setBackgroundColor(CANVAS);
        scroll.setFillViewport(true);
        scroll.setClipToPadding(false);
        root.addView(scroll, new LinearLayout.LayoutParams(-1, 0, 1));
        body = col();
        body.setFocusableInTouchMode(true);
        body.setPadding(dp(16), dp(16), dp(16), dp(24));
        scroll.addView(body);
        chatComposer = col();
        chatComposer.setBackgroundColor(CANVAS);
        chatComposer.setPadding(dp(10), 0, dp(10), 0);
        chatComposer.setVisibility(View.GONE);
        root.addView(chatComposer, lp(-1, -2));
        bottomRegion = new FrameLayout(this);
        bottomRegion.setBackgroundColor(CANVAS);
        bottomRegion.setPadding(dp(10), dp(5), dp(10), dp(8));
        bottomRegion.setVisibility(View.GONE);
        bottom = row();
        bottom.setGravity(Gravity.CENTER);
        bottom.setPadding(dp(4), dp(4), dp(4), dp(4));
        GradientDrawable dock = bg(WHITE);
        dock.setStroke(dp(1), LINE);
        bottom.setBackground(dock);
        bottomRegion.addView(bottom, new FrameLayout.LayoutParams(-1, -2));
        root.addView(bottomRegion, lp(-1, -2));
        setContentView(root);

        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            Insets safe = insets.getInsets(WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout());
            Insets ime = insets.getInsets(WindowInsetsCompat.Type.ime());
            root.setPadding(safe.left, 0, safe.right, Math.max(safe.bottom, ime.bottom));
            ViewGroup.LayoutParams space = statusSpace.getLayoutParams();
            if (space.height != safe.top) {
                space.height = safe.top;
                statusSpace.setLayoutParams(space);
            }
            keyboardVisible = insets.isVisible(WindowInsetsCompat.Type.ime());
            updateNavigationVisibility();
            return insets;
        });
        ViewCompat.requestApplyInsets(root);
    }

    private GradientDrawable outline(int fill) {
        GradientDrawable shape = bg(fill);
        shape.setStroke(dp(1), LINE);
        return shape;
    }
    private android.graphics.drawable.RippleDrawable pressable(int fill, int ripple) {
        return new android.graphics.drawable.RippleDrawable(
                android.content.res.ColorStateList.valueOf(ripple), outline(fill), bg(WHITE));
    }
    private TextView txt(String value,int size,int color,boolean bold){TextView t=new TextView(this);t.setText(value);t.setTextSize(size >= 19 ? size - 2 : size);t.setTextColor(color);applyTypography(t, bold ? 700 : 500);t.setLineSpacing(dp(2),1f);return t;}
    private void applyTypography(TextView view, int weight) {
        view.setTypeface(manrope);
        if (!view.setFontVariationSettings("'wght' " + weight)) {
            view.setTypeface(Typeface.create(manrope, weight >= 650 ? Typeface.BOLD : Typeface.NORMAL));
        }
    }
    private void label(String value,int size){if(value==null||value.isEmpty())return;TextView t=txt(value,size,INK,false);t.setPadding(0,dp(3),0,dp(5));body.addView(t);}
    private void title(String eyebrow,String heading,String subtitle){
        TextView e=txt(eyebrow.toUpperCase(Locale.ROOT),12,GREEN,true);e.setLetterSpacing(.11f);body.addView(e);
        TextView h=txt(heading,30,INK,true);applyTypography(h, 750);h.setPadding(0,dp(5),0,dp(4));body.addView(h);
        ViewCompat.setAccessibilityHeading(h, true);
        if(subtitle!=null&&!subtitle.isEmpty()){TextView s=txt(subtitle,14,MUTED,false);s.setPadding(0,0,0,dp(13));body.addView(s);}
        else spacer(16);
    }
    private LinearLayout card(){LinearLayout c=col();c.setPadding(dp(16),dp(14),dp(16),dp(14));c.setBackground(outline(WHITE));LinearLayout.LayoutParams p=lp(-1,-2);p.bottomMargin=dp(12);body.addView(c,p);return c;}
    private LinearLayout inlineCard(LinearLayout parent){LinearLayout c=col();c.setPadding(dp(14),dp(12),dp(14),dp(12));c.setBackground(outline(WHITE));LinearLayout.LayoutParams p=lp(-1,-2);p.bottomMargin=dp(9);parent.addView(c,p);return c;}
    private void spacer(int h){View v=new View(this);body.addView(v,lp(1,h));}
    private Button action(String text, Runnable callback) {
        Button button = new Button(this);
        button.setText(text);
        applyTypography(button, 700);
        button.setOnClickListener(view -> callback.run());
        return button;
    }
    private void addAction(String text,Runnable callback){LinearLayout.LayoutParams p=lp(-2,-2);p.bottomMargin=dp(8);body.addView(action(text,callback),p);}
    private void drawFilters(LinearLayout panel, String[] names, String selected, Consumer<String> choose) {
        panel.removeAllViews();
        int width = getResources().getConfiguration().screenWidthDp - 36;
        int minWidth = (int) Math.ceil(85 * Math.max(1f, getResources().getConfiguration().fontScale));
        int columns = Math.min(4, Math.max(1, (width + 6) / (minWidth + 6)));
        for (int start = 0; start < names.length; start += columns) {
            LinearLayout line = row();
            line.setGravity(Gravity.TOP);
            panel.addView(line, lp(-1, -2));
            for (int i = start; i < Math.min(start + columns, names.length); i++) {
                String name = names[i];
                boolean active = name.equals(selected);
                Button filter = action(name, () -> choose.accept(name));
                styleFilter(filter, active);
                filter.setPadding(dp(5), dp(8), dp(5), dp(8));
                LinearLayout.LayoutParams cell = new LinearLayout.LayoutParams(0, -2, 1);
                cell.setMarginStart(i == start ? 0 : dp(6));
                cell.bottomMargin = dp(6);
                line.addView(filter, cell);
            }
        }
    }
    private void styleFilter(Button filter, boolean active) {
        filter.setSelected(active);
        filter.setTextColor(active ? WHITE : FOREST);
        filter.setBackground(pressable(active ? GREEN : PALE, active ? 0x28ffffff : 0x240b4d47));
    }
    private void updateNavigationVisibility() {
        boolean signedIn = currentData != null && currentData.has("user");
        boolean canGoBack = signedIn ? !"home".equals(currentView) : !"login".equals(authMode);
        toolbarBack.setVisibility(canGoBack ? View.VISIBLE : View.GONE);
        toolbarInbox.setVisibility(signedIn ? View.VISIBLE : View.GONE);
        toolbarSearch.setVisibility(signedIn ? View.VISIBLE : View.GONE);
        bottomRegion.setVisibility(signedIn && !keyboardVisible ? View.VISIBLE : View.GONE);
    }

    private void drawBottom() {
        bottom.removeAllViews();
        updateNavigationVisibility();
        if (currentData == null || !currentData.has("user")) return;
        toolbarTitle.setText(user().optString("workspace", "Azenta"));
        String[] labels = {"Home", "Targets", "Tasks", "Chat", "Inbox"};
        String[] views = {"home", "objectives", "tasks", "chat", "inbox"};
        String active = switch (currentView) {
            case "objective" -> "objectives";
            case "task_discussion" -> "tasks";
            default -> currentView;
        };
        for (int i = 0; i < views.length; i++) {
            String destination = views[i];
            boolean selected = destination.equals(active);
            LinearLayout tab = col();
            tab.setGravity(Gravity.CENTER);
            tab.setPadding(dp(2), dp(5), dp(2), dp(5));
            tab.setMinimumHeight(dp(52));
            tab.setSelected(selected);
            tab.setFocusable(true);
            tab.setContentDescription(labels[i]);
            tab.setBackgroundResource(R.drawable.navigation_tab);
            int tone = selected ? GREEN : MUTED;
            tab.addView(new WorkspaceIcon(this, destination, tone), lp(22, 22));
            TextView caption = txt(labels[i], 11, selected ? FOREST : MUTED, selected);
            caption.setGravity(Gravity.CENTER);
            caption.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO);
            tab.addView(caption, lp(-1, -2));
            LinearLayout.LayoutParams tabParams = new LinearLayout.LayoutParams(0, -2, 1);
            tabParams.setMarginStart(i == 0 ? 0 : dp(4));
            bottom.addView(tab, tabParams);
            tab.setOnClickListener(view -> open(destination));
        }
    }
    private void openMore() {
        LinearLayout sheet = col();
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(12), dp(18), dp(4));
        AlertDialog menu = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, "Workspace menu", menu);
        ScrollView content = boundedScroll(.69f);
        panel.addView(content, lp(-1, -2));
        sheet.setPadding(0, 0, 0, dp(10));
        content.addView(sheet);
        if (currentData != null && currentData.has("user")) {
            menuSection(sheet, "Business");
            boolean employee = "Employee".equals(user().optString("role"));
            menuRow(sheet, menu, employee ? "My business work" : "Business work queue", null, "tasks", () -> openBusiness("/?p=business"));
            menuRow(sheet, menu, "Search workspace", "Products, companies and assigned work", "search", this::openWorkspaceSearch);
            menuRow(sheet, menu, "Outstanding bills", "Collections and payment promises", "inbox", () -> openBusiness("/?p=bills"));
            if (!employee) {
                menuRow(sheet, menu, "Generate quotation", "Create a customer-ready A4 PDF", "print", () -> openBusiness("/?p=quote_create"));
            }
            menuRow(sheet, menu, "Pricing & quotations", "Supplier prices, remarks and issued quotations", "tasks", () -> openBusiness("/?p=quotes"));
            if (user().optBoolean("catalogAccess", !employee || user().optBoolean("companyReview"))) {
                menuRow(sheet, menu, "Catalog", "Products, customers and vendors", "search", () -> openBusiness("/?p=catalog"));
            }
            if ("Admin".equals(user().optString("role"))) {
                menuRow(sheet, menu, "Accounting imports", "Tally, Odoo or Zoho Books", "inbox", () -> openBusiness("/?p=imports"));
                menuRow(sheet, menu, "Companies", "Settings and workstation keys", "home", () -> openBusiness("/?p=companies"));
            }
            menuSection(sheet, "Team");
            menuRow(sheet, menu, "Meetings & agenda", null, "calendar", () -> open("meetings"));
            menuRow(sheet, menu, "People directory", null, "home", () -> open("team"));
            menuRow(sheet, menu, "Account & license", null, "next", () -> open("account"));
            menuRow(sheet, menu, "Privacy & grievances", null, "next", () -> openBusiness("/?p=privacy_cases"));
            if (user().optBoolean("platform")) {
                menuRow(sheet, menu, "Platform admin", "Workspace licenses", "next", () -> openBusiness("/?p=platform"));
                menuRow(sheet, menu, "Platform operations", null, "next", () -> openBusiness("/?p=operations"));
                menuRow(sheet, menu, "Grievance case queue", null, "inbox", () -> openBusiness("/?p=privacy_queue"));
            }
        }
        menuSection(sheet, "App");
        menuRow(sheet, menu, "Check for app update", null, "next", () -> checkUpdate(true));
        menuRow(sheet, menu, "Refresh screen", null, "next", () -> fetch(currentView, false));
        showWorkspaceDialog(menu, Gravity.BOTTOM);
    }

    private void menuSection(LinearLayout parent, String name) {
        TextView text = txt(name, 13, GREEN, true);
        text.setPadding(0, dp(16), 0, dp(5));
        parent.addView(text);
    }

    private void menuRow(LinearLayout parent, AlertDialog dialog, String title, String hint, String icon, Runnable onClick) {
        LinearLayout tile = row();
        tile.setMinimumHeight(dp(52));
        tile.setPadding(dp(10), dp(6), dp(10), dp(6));
        tile.setBackground(pressable(WHITE, 0x200b4d47));
        tile.addView(new WorkspaceIcon(this, icon, GREEN), lp(20, 20));
        LinearLayout text = col();
        text.setPadding(dp(12), 0, dp(8), 0);
        text.addView(txt(title, 15, INK, true));
        if (hint != null) text.addView(txt(hint, 12, MUTED, false));
        tile.addView(text, new LinearLayout.LayoutParams(0, -2, 1));
        tile.addView(new WorkspaceIcon(this, "next", MUTED), lp(16, 16));
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.bottomMargin = dp(3);
        parent.addView(tile, layout);
        tile.setFocusable(true);
        tile.setOnClickListener(view -> { dialog.dismiss(); onClick.run(); });
    }

    private TextView selector(LinearLayout parent, String label, String value, String icon, Runnable onClick) {
        TextView caption = txt(label, 13, GREEN, true);
        parent.addView(caption, lp(-1, -2));
        LinearLayout tile = row();
        tile.setMinimumHeight(dp(52));
        tile.setPadding(dp(12), dp(7), dp(12), dp(7));
        tile.setBackground(outline(WHITE));
        tile.addView(new WorkspaceIcon(this, icon, GREEN), lp(19, 19));
        TextView title = txt(value, 15, INK, true);
        title.setPaddingRelative(dp(10), 0, dp(8), 0);
        tile.addView(title, new LinearLayout.LayoutParams(0, -2, 1));
        WorkspaceIcon chevron = new WorkspaceIcon(this, "next", GREEN);
        chevron.setRotation(90);
        tile.addView(chevron, lp(15, 15));
        tile.setId(View.generateViewId());
        caption.setLabelFor(tile.getId());
        tile.setFocusable(true);
        tile.setOnClickListener(view -> onClick.run());
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.topMargin = dp(4);
        layout.bottomMargin = dp(12);
        parent.addView(tile, layout);
        return title;
    }

    private void showChoices(String title, List<String> labels, List<String> descriptions, int active, IntConsumer choose) {
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(14), dp(18), dp(12));
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, title, dialog);
        ScrollView scroller = boundedScroll(.62f);
        LinearLayout items = col();
        items.setPadding(0, dp(6), 0, 0);
        scroller.addView(items);
        panel.addView(scroller, lp(-1, -2));
        for (int i = 0; i < labels.size(); i++) {
            int index = i;
            boolean selected = i == active;
            String subtitle = descriptions == null ? null : descriptions.get(i);
            menuRow(items, dialog, labels.get(i), subtitle, selected ? "tasks" : "next", () -> choose.accept(index));
            View option = items.getChildAt(i);
            option.setSelected(selected);
            if (selected) option.setBackground(pressable(PALE, 0x200b4d47));
        }
        showWorkspaceDialog(dialog, Gravity.BOTTOM);
    }

    private void dialogHeading(LinearLayout panel, String title, AlertDialog dialog) {
        LinearLayout heading = row();
        TextView name = txt(title, 22, INK, true);
        ViewCompat.setAccessibilityHeading(name, true);
        heading.addView(name, new LinearLayout.LayoutParams(0, -2, 1));
        Button close = action("Close", dialog::dismiss);
        close.setBackground(pressable(PALE, 0x200b4d47));
        close.setTextColor(GREEN);
        heading.addView(close, lp(-2, -2));
        LinearLayout.LayoutParams spacing = lp(-1, -2);
        spacing.bottomMargin = dp(10);
        panel.addView(heading, spacing);
    }

    private ScrollView boundedScroll(float screenFraction) {
        return new ScrollView(this) {
            @Override protected void onMeasure(int width, int height) {
                int limit = dp(getResources().getConfiguration().screenHeightDp * screenFraction);
                int mode = MeasureSpec.getMode(height);
                if (mode != MeasureSpec.UNSPECIFIED) limit = Math.min(limit, MeasureSpec.getSize(height));
                super.onMeasure(width, MeasureSpec.makeMeasureSpec(limit, MeasureSpec.AT_MOST));
            }
        };
    }

    private void showWorkspaceDialog(AlertDialog dialog, int gravity) {
        dialog.show();
        Window window = dialog.getWindow();
        window.setBackgroundDrawable(new android.graphics.drawable.InsetDrawable(outline(CANVAS), dp(8)));
        window.setGravity(gravity);
        window.setLayout(-1, -2);
    }

    private void openWorkspaceSearch() {
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(14), dp(18), dp(14));
        panel.setFocusableInTouchMode(true);
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, "Search workspace", dialog);
        LinearLayout scope = col();
        panel.addView(scope, lp(-1, -2));
        EditText query = formField(panel, "Search", "GSTIN, CIN, SKU, invoice or task", "", InputType.TYPE_CLASS_TEXT, 100);
        query.setImeOptions(android.view.inputmethod.EditorInfo.IME_ACTION_SEARCH);
        TextView state = txt("Search work, chat and business records.", 13, MUTED, false);
        state.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        LinearLayout.LayoutParams statusLayout = lp(-1, -2);
        statusLayout.topMargin = dp(8);
        panel.addView(state, statusLayout);
        LinearLayout results = col();
        results.setPadding(0, dp(8), 0, 0);
        ScrollView list = boundedScroll(.44f);
        list.addView(results);
        list.setVisibility(View.GONE);
        panel.addView(list, lp(-1, -2));
        showWorkspaceDialog(dialog, Gravity.TOP);
        panel.requestFocus();
        dialog.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
                | WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_HIDDEN);

        List<Integer> companyIds = new ArrayList<>(Collections.singletonList(-1));
        List<String> companyNames = new ArrayList<>(Collections.singletonList("All companies"));
        int[] selection = {0};
        boolean[] loaded = {false};
        int[] sequence = {0};
        Runnable search = () -> {
            final int ticket = ++sequence[0];
            final String term = query.getText().toString().trim();
            final int company = companyIds.get(selection[0]);
            final String searchScope = company < 0 ? "scope=all" : "company=" + company;
            if (term.isEmpty()) {
                results.removeAllViews();
                list.setVisibility(View.GONE);
                state.setText("Search work, chat and business records.");
                if (loaded[0]) return;
            } else state.setText("Searching…");
            String session = cookie();
            handler.postDelayed(() -> {
                if (!dialog.isShowing() || ticket != sequence[0]) return;
                lookup.execute(() -> {
                    JSONObject data = null;
                    HttpURLConnection connection = null;
                    try {
                        connection = NativeAlerts.open("/?p=business_lookup&" + searchScope + "&q=" + enc(term), session);
                        if (connection.getResponseCode() == 200) data = new JSONObject(NativeAlerts.read(connection.getInputStream()));
                    } catch (IOException | JSONException ignored) {
                    } finally {
                        if (connection != null) connection.disconnect();
                    }
                    JSONObject response = data;
                    runOnUiThread(() -> {
                        if (!dialog.isShowing() || ticket != sequence[0]) return;
                        results.removeAllViews();
                        list.setVisibility(View.GONE);
                        if (response == null) { state.setText("Search is unavailable. Try again."); return; }
                        if (!loaded[0]) {
                            loaded[0] = true;
                            JSONArray options = response.optJSONArray("companies");
                            for (int i = 0; options != null && i < options.length(); i++) {
                                JSONObject option = options.optJSONObject(i);
                                if (option == null) continue;
                                companyIds.add(option.optInt("company"));
                                companyNames.add(option.optString("name"));
                            }
                            scope.setVisibility(companyIds.size() > 2 ? View.VISIBLE : View.GONE);
                        }
                        JSONArray items = response.optJSONArray("items");
                        int count = items == null ? 0 : items.length();
                        list.setVisibility(count == 0 ? View.GONE : View.VISIBLE);
                        list.scrollTo(0, 0);
                        state.setText(term.isEmpty() ? "Search work, chat and business records."
                                : count == 0 ? "No matches. Try a name, reference, or shorter phrase."
                                : count + (count == 1 ? " result" : " results"));
                        for (int i = 0; i < count; i++) {
                            JSONObject item = items.optJSONObject(i);
                            if (item == null) continue;
                            menuRow(results, dialog, item.optString("title"),
                                    item.optString("type") + " · " + item.optString("detail"), "search",
                                    () -> openDestination(item.optString("path")));
                        }
                    });
                });
            }, 250);
        };
        TextView[] selectedCompany = new TextView[1];
        selectedCompany[0] = selector(scope, "Company scope", "All companies", "home", () -> {
            if (!loaded[0]) return;
            showChoices("Search companies", companyNames, null, selection[0], index -> {
                selection[0] = index;
                selectedCompany[0].setText(companyNames.get(index));
                search.run();
            });
        });
        scope.setVisibility(View.GONE);
        query.addTextChangedListener(new android.text.TextWatcher() {
            public void beforeTextChanged(CharSequence value, int start, int count, int after) {}
            public void onTextChanged(CharSequence value, int start, int before, int count) { search.run(); }
            public void afterTextChanged(android.text.Editable value) {}
        });
        query.setOnEditorActionListener((view, actionId, event) -> {
            if (actionId != android.view.inputmethod.EditorInfo.IME_ACTION_SEARCH) return false;
            hideKeyboard(query);
            search.run();
            return true;
        });
        search.run();
    }

    private void open(String view) {
        View focused = getCurrentFocus();
        if (focused instanceof EditText) hideKeyboard(focused);
        fetch(view, true);
    }
    private void fetch(String view, boolean navigate) {
        if (!navigate && navigating) return;
        navigating = navigate;
        int ticket = ++requestId;
        if (pageRequest != null) pageRequest.cancel(false);
        if (navigate) handler.postDelayed(() -> {
            if (ticket == requestId && navigating) navigationProgress.setVisibility(View.VISIBLE);
        }, 180);
        String query = "/?p=api&view=" + enc(view) + switch (view) {
            case "objective" -> "&id=" + objectiveId + objectivePageQuery();
            case "chat" -> "&peer=" + chatPeer;
            case "task_discussion" -> "&id=" + discussionTaskId;
            case "meetings" -> "&id=" + meetingFocusId + "&group=" + (showPastMeetings ? "history" : "upcoming");
            case "inbox" -> (unreadOnly ? "&unread=1" : "") + "&category=" + enc(inboxCategory);
            case "tasks" -> "&filter=" + enc(taskFilter) + "&q=" + enc(taskSearch);
            default -> "";
        } + "&page=" + ("meetings".equals(view) && meetingFocusId != 0 ? 1 : listPages.getOrDefault(view, 1))
                + "&size=" + listSizes.getOrDefault(view, 25);
        pageRequest = io.submit(() -> {
            HttpURLConnection connection = null;
            try {
                connection = NativeAlerts.open(query, cookie());
                int status = connection.getResponseCode();
                captureSession(connection);
                JSONObject data = status == 200 || status == 401
                        ? new JSONObject(NativeAlerts.read(status == 401 ? connection.getErrorStream() : connection.getInputStream()))
                        : null;
                runOnUiThread(() -> {
                    if (!finishNavigation(ticket)) return;
                    if (status == 401) {
                        currentData = data;
                        taskSearch = "";
                        taskFilter = "Open";
                        listPages.clear();
                        listSizes.clear();
                        showLogin(false);
                    } else if (data != null) {
                        boolean changed = !view.equals(currentView);
                        if ("chat".equals(currentView)) chatGeneration++;
                        currentView = view;
                        currentData = data;
                        JSONObject pagination = data.optJSONObject("pagination");
                        if (pagination != null) listPages.put(view, pagination.optInt("page", 1));
                        drawBottom();
                        render(view, data);
                        if (pagination != null && !"chat".equals(view) && !"inbox".equals(view)) paginationBar(body, view, view, pagination);
                        if (navigate && changed) {
                            body.animate().cancel();
                            body.setAlpha(.86f);
                            body.animate().alpha(1f).setDuration(150).start();
                        }
                        askForNotifications();
                        NativeAlerts.refreshAsync(this);
                    } else toast("This screen could not load. Try again from the workspace menu.");
                    scheduleChatPoll();
                });
            } catch (IOException | JSONException error) {
                runOnUiThread(() -> {
                    if (!finishNavigation(ticket)) return;
                    if (currentData == null) showLogin(true);
                    else toast("Connection problem. Try opening the screen again.");
                    scheduleChatPoll();
                });
            } finally {
                if (connection != null) connection.disconnect();
            }
        });
    }

    private boolean finishNavigation(int ticket) {
        if (ticket != requestId || isFinishing() || isDestroyed()) return false;
        navigating = false;
        navigationProgress.setVisibility(View.INVISIBLE);
        return true;
    }
    private void goToPage(String view, int page) {
        goToPage(view, view, page);
    }

    private void goToPage(String view, String key, int page) {
        if ("meetings".equals(view)) meetingFocusId = 0;
        listPages.put(key, page);
        fetch(view, true);
    }

    private String objectivePageQuery() {
        StringBuilder query = new StringBuilder();
        for (String section : Arrays.asList("tasks_page", "docs_page", "progress_page")) {
            String key = "objective:" + objectiveId + ":" + section;
            query.append("&").append(section).append("=").append(listPages.getOrDefault(key, 1));
            query.append("&").append(section).append("_size=").append(listSizes.getOrDefault(key, 25));
        }
        return query.toString();
    }

    private void objectivePager(LinearLayout parent, JSONObject data, String section) {
        JSONObject sections = data.optJSONObject("sections");
        JSONObject page = sections == null ? null : sections.optJSONObject(section);
        if (page != null) paginationBar(parent, "objective", "objective:" + objectiveId + ":" + section, page);
    }

    private void paginationBar(LinearLayout parent, String view, String key, JSONObject pagination) {
        int page = pagination.optInt("page", 1);
        int pages = pagination.optInt("pages", 1);
        int size = pagination.optInt("size", 25);
        int total = pagination.optInt("total");
        LinearLayout panel = col();
        panel.setBackground(outline(WHITE));
        panel.setPadding(dp(12), dp(8), dp(12), dp(8));
        LinearLayout.LayoutParams position = lp(-1, -2);
        position.topMargin = dp(12);
        position.bottomMargin = dp(8);
        if (parent == body && !"task_discussion".equals(view) && !"inbox".equals(view)) {
            parent.addView(panel, Math.min(3, parent.getChildCount()), position);
        }
        else parent.addView(panel, position);
        panel.addView(txt("Page " + page + " of " + pages + " · " + total + " items", 14, INK, true));
        if (pages > 1) {
            Button previous = action("Previous", () -> goToPage(view, key, page - 1));
            previous.setEnabled(page > 1);
            Button next = action("Next", () -> goToPage(view, key, page + 1));
            next.setEnabled(page < pages);
            spacedActions(panel, previous, next);
        }
        List<String> sizes = Arrays.asList("10", "25", "50", "100");
        Button pageSize = action(size + " per page", () ->
                showChoices("Items per page", sizes, null, sizes.indexOf(String.valueOf(size)), index -> {
                    listSizes.put(key, Integer.parseInt(sizes.get(index)));
                    goToPage(view, key, 1);
                }));
        styleFilter(pageSize, false);
        if (pages <= 2) {
            spacedActions(panel, pageSize);
            return;
        }
        Button jump = action("Go to page", () -> {
            LinearLayout field = col();
            field.setPadding(dp(16), 0, dp(16), 0);
            EditText number = formField(field, "Page number", "1 to " + pages, String.valueOf(page), InputType.TYPE_CLASS_NUMBER, 10);
            AlertDialog dialog = new AlertDialog.Builder(this).setTitle("Go to page").setView(field)
                    .setNegativeButton("Cancel", null).setPositiveButton("Go", null).create();
            dialog.show();
            dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(button -> {
                try {
                    int requested = Integer.parseInt(number.getText().toString());
                    if (requested < 1 || requested > pages) throw new NumberFormatException();
                    dialog.dismiss();
                    goToPage(view, key, requested);
                } catch (NumberFormatException invalid) { number.setError("Enter a page from 1 to " + pages); }
            });
        });
        styleFilter(jump, false);
        spacedActions(panel, pageSize, jump);
    }

    private void spacedActions(LinearLayout parent, Button... buttons) {
        var config = getResources().getConfiguration();
        boolean stacked = config.screenWidthDp - 64 < 235 * Math.max(1f, config.fontScale);
        LinearLayout group = stacked ? col() : row();
        group.setGravity(Gravity.TOP);
        group.setBaselineAligned(false);
        LinearLayout.LayoutParams container = lp(-1, -2);
        container.topMargin = dp(8);
        parent.addView(group, container);
        for (int i = 0; i < buttons.length; i++) {
            Button button = buttons[i];
            button.setMinHeight(dp(48));
            LinearLayout.LayoutParams cell = stacked ? lp(-1, -2) : new LinearLayout.LayoutParams(0, -2, 1);
            if (i > 0 && stacked) cell.topMargin = dp(8);
            else if (i > 0) cell.setMarginStart(dp(8));
            group.addView(button, cell);
        }
    }
    private void captureSession(HttpURLConnection connection) {
        for (Map.Entry<String,List<String>> header : connection.getHeaderFields().entrySet()) {
            if (!"Set-Cookie".equalsIgnoreCase(header.getKey())) continue;
            for (String value : header.getValue()) {
                if (value.startsWith("azenta=")) {
                    getSharedPreferences("session", 0).edit()
                        .putString("cookie", value.split(";", 2)[0]).apply();
                }
            }
        }
    }

    private String cookie(){return getSharedPreferences("session",0).getString("cookie",null);}
    private void askForNotifications(){if(Build.VERSION.SDK_INT>=33&&currentData!=null&&currentData.has("user")&&!getPreferences(0).getBoolean("asked_notifications",false)){getPreferences(0).edit().putBoolean("asked_notifications",true).apply();requestPermissions(new String[]{Manifest.permission.POST_NOTIFICATIONS},9);}}
    private static String enc(String s){try{return URLEncoder.encode(s,"UTF-8");}catch(Exception e){return s;}}
    private void post(Map<String,String> fields,Runnable success){
        post(fields, success, null);
    }
    private void post(Map<String,String> fields,Runnable success,Consumer<String> failure){
        fields.put("csrf",currentData==null?"":currentData.optString("csrf"));
        String session = cookie();
        Consumer<String> showError = failure == null ? this::toast : failure;
        io.execute(() -> {
            HttpURLConnection connection = null;
            try {
                connection = NativeAlerts.open("/", session);
                connection.setRequestMethod("POST");
                connection.setDoOutput(true);
                connection.setRequestProperty("Content-Type","application/x-www-form-urlencoded; charset=UTF-8");
                if (failure != null) connection.setRequestProperty("Accept", "application/json");
                StringJoiner form = new StringJoiner("&");
                fields.forEach((key, value) -> form.add(enc(key) + "=" + enc(value)));
                try (OutputStream out = connection.getOutputStream()) {
                    out.write(form.toString().getBytes(StandardCharsets.UTF_8));
                }
                int status = connection.getResponseCode();
                captureSession(connection);
                String payload = NativeAlerts.read(status >= 400 ? connection.getErrorStream() : connection.getInputStream());
                if (status == 303 || status == 204 || (status == 200 && failure != null)) {
                    runOnUiThread(() -> {
                        if (isDestroyed()) return;
                        if (success != null) success.run();
                        else fetch(currentView, false);
                    });
                } else {
                    String error = status == 422 ? "Please check the fields and try again." : "Could not save. Try again.";
                    if (failure != null) {
                        try { error = new JSONObject(payload).optString("error", error); }
                        catch (JSONException ignored) {}
                    }
                    String message = error;
                    runOnUiThread(() -> { if (!isDestroyed()) showError.accept(message); });
                }
            } catch (IOException error) {
                runOnUiThread(() -> { if (!isDestroyed()) showError.accept("Could not connect to Azenta. Try again."); });
            } finally {
                if (connection != null) connection.disconnect();
            }
        });
    }
    private Map<String,String> fields(String action){Map<String,String> f=new LinkedHashMap<>();f.put("action",action);return f;}
    private EditText edit(String hint,int type){EditText e=new EditText(this);e.setHint(hint);e.setTextSize(15);e.setTextColor(INK);e.setHintTextColor(MUTED);applyTypography(e, 500);e.setPadding(dp(14),dp(11),dp(14),dp(11));e.setMinHeight(dp(50));e.setBackground(outline(WHITE));e.setInputType(type);applyTypography(e, 500);LinearLayout.LayoutParams p=lp(-1,-2);p.bottomMargin=dp(10);body.addView(e,p);return e;}
    private void showLogin(boolean offline){
        chatComposer.setVisibility(View.GONE);
        chatHeader.setVisibility(View.GONE);
        chatDrafts.clear();
        pendingMessages.clear();
        if(currentData==null){currentData=new JSONObject();try{currentData.put("csrf","");}catch(JSONException ignored){}}drawBottom();toolbarTitle.setText("Azenta workspace");body.removeAllViews();
        LinearLayout hero = card();
        hero.setBackground(workspaceHero());
        hero.setPadding(dp(22), dp(24), dp(22), dp(26));
        TextView welcome = txt("Azenta workspace", 13, 0xffb9d8cc, true);
        hero.addView(welcome);
        TextView heading = txt(authTitle(), 32, WHITE, true);
        ViewCompat.setAccessibilityHeading(heading, true);
        heading.setPadding(0, dp(6), 0, 0);
        hero.addView(heading);
        if (offline) {
            hero.addView(txt("Check your connection and try again.", 14, WHITE, false));
            addAction("Retry connection", () -> fetch("home", false));
        }
        label("Work email address", 13);
        EditText email=edit("Work email address",InputType.TYPE_CLASS_TEXT|InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS);email.setSingleLine(true);
        email.setAutofillHints(View.AUTOFILL_HINT_EMAIL_ADDRESS);
        label(authMode.equals("recover") ? "New password" : "Password", 13);
        EditText password=edit(authMode.equals("recover")?"New password (12–72 bytes)":"Password",InputType.TYPE_CLASS_TEXT|InputType.TYPE_TEXT_VARIATION_PASSWORD);password.setSingleLine(true);
        password.setAutofillHints(authMode.equals("login") ? View.AUTOFILL_HINT_PASSWORD : "newPassword");
        EditText recoveryCode=authMode.equals("recover")?edit("Recovery code",InputType.TYPE_CLASS_TEXT):null;if(recoveryCode!=null)recoveryCode.setSingleLine(true);
        EditText name=null,workspace=null,token=null;
        if(authMode.equals("register")||authMode.equals("join")){name=edit("Your name",InputType.TYPE_CLASS_TEXT);name.setSingleLine(true);}
        if(authMode.equals("register")){workspace=edit("Organization name",InputType.TYPE_CLASS_TEXT);workspace.setSingleLine(true);}
        if(authMode.equals("join")){
            token=edit("One-time invitation token",InputType.TYPE_CLASS_TEXT);token.setSingleLine(true);
            label("Enter the name on your invitation and choose your own email and password.", 13);
        }
        CheckBox privacy = new CheckBox(this);
        privacy.setText("I have read the privacy notice");
        if (name != null) {
            addAction("Read privacy notice", () -> openBusiness("/?p=privacy"));
            body.addView(privacy);
        }
        EditText finalName=name,finalWorkspace=workspace,finalToken=token,finalRecoveryCode=recoveryCode;
        LinearLayout.LayoutParams buttonp=lp(-1,50);Button go=action(authTitle(),()->{Map<String,String> f=fields(authMode);f.put("email",email.getText().toString().trim());f.put("password",password.getText().toString());if(finalRecoveryCode!=null)f.put("code",finalRecoveryCode.getText().toString());if(finalName!=null){
            if (!privacy.isChecked()) { toast("Acknowledge the privacy notice to continue."); return; }
            f.put("name",finalName.getText().toString());
            f.put("privacy_ack","1");
            f.put("privacy_version",currentData.optString("privacyVersion"));
        }if(finalWorkspace!=null)f.put("workspace",finalWorkspace.getText().toString());if(finalToken!=null)f.put("token",finalToken.getText().toString());post(f,()->open("home"));});body.addView(go,buttonp);
        LinearLayout links = row();
        links.setGravity(Gravity.TOP);
        links.setPadding(0, dp(8), 0, 0);
        String[] modes = {"login", "register", "join", "recover"};
        String[] names = {"Sign in", "Create", "Join invite", "Recover"};
        for (int i = 0; i < modes.length; i++) {
            String mode = modes[i];
            if (mode.equals(authMode)) continue;
            Button link = action(names[i], () -> {
                authMode = mode;
                showLogin(false);
            });
            link.setTextSize(12);
            link.setPadding(dp(4), dp(4), dp(4), dp(4));
            LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(0, -2, 1);
            params.setMarginStart(links.getChildCount() == 0 ? 0 : dp(6));
            links.addView(link, params);
        }
        body.addView(links);
        scroll.scrollTo(0,0);
    }
    private String authTitle(){return switch(authMode){case "register"->"Create a workspace";case "join"->"Accept invitation";case "recover"->"Recover account";default->"Sign in";};}
    private void render(String view,JSONObject d){chatComposer.setVisibility(View.GONE);chatHeader.setVisibility(View.GONE);body.removeAllViews();switch(view){case "home"->home(d);case "objectives"->objectives(d);case "objective"->objective(d);case "tasks"->tasks(d);case "task_discussion"->taskDiscussion(d);case "chat"->chat(d);case "inbox"->inbox(d);case "meetings"->meetings(d);case "team"->team(d);case "account"->account(d);default->home(d);}if (!view.equals("chat")) scroll.scrollTo(0,0);}
    private JSONObject user(){return currentData==null?new JSONObject():currentData.optJSONObject("user");}
    private void home(JSONObject data) {
        JSONObject person = data.optJSONObject("user");
        JSONObject metrics = data.optJSONObject("metrics");
        LinearLayout hero = card();
        hero.setBackground(workspaceHero());
        hero.setPadding(dp(22), dp(21), dp(22), dp(22));
        hero.addView(txt(data.optString("date", "Today"), 13, 0xffd7eae4, true));
        TextView greeting = txt("Hello, " + first(person.optString("name")) + ".", 31, WHITE, true);
        greeting.setPadding(0, dp(5), 0, dp(12));
        ViewCompat.setAccessibilityHeading(greeting, true);
        hero.addView(greeting);
        int openCount = metrics == null ? 0 : metrics.optInt("openTasks");
        TextView workload = txt(openCount + (openCount == 1 ? " open task" : " open tasks"), 13, FOREST, true);
        workload.setBackground(bg(HIGHLIGHT));
        workload.setPadding(dp(11), dp(5), dp(11), dp(5));
        hero.addView(workload, lp(-2, -2));

        LinearLayout totals = row();
        totals.setGravity(Gravity.TOP);
        addMetric(totals, "Active targets", metrics, "active", PALE);
        addMetric(totals, "Overdue", metrics, "late", 0xfff6ebdd);
        addMetric(totals, "Reached", metrics, "complete", WHITE);
        LinearLayout.LayoutParams totalsLayout = lp(-1, -2);
        totalsLayout.bottomMargin = dp(16);
        body.addView(totals, totalsLayout);
        LinearLayout shortcuts = card();
        TextView shortcutsHeading = txt("Business records", 18, INK, true);
        ViewCompat.setAccessibilityHeading(shortcutsHeading, true);
        shortcuts.addView(shortcutsHeading);
        workspaceShortcut(shortcuts, "Outstanding bills", "Invoices, payment status and collection follow-ups", "inbox", "/?p=bills");
        workspaceShortcut(shortcuts, "Pricing and quotations", "Supplier offers, dispatch and delivery", "print", "/?p=quotes");
        if (person.optBoolean("catalogAccess")) {
            workspaceShortcut(shortcuts, "Catalog", "Product stock, taxes, customers and vendors", "search", "/?p=catalog");
        }
        if ("Admin".equals(person.optString("role"))) {
            workspaceShortcut(shortcuts, "Accounting imports", "Tally sync status and import history", "refresh", "/?p=imports");
            workspaceShortcut(shortcuts, "Companies", "Company details and Tally connections", "home", "/?p=companies");
        }
        addSectionHeading("My open tasks", "View all", () -> {
            taskFilter = "Open";
            open("tasks");
        });
        JSONArray tasks = data.optJSONArray("tasks");
        int shown = 0;
        if (tasks != null) {
            for (int i = 0; i < tasks.length() && shown < 4; i++) {
                JSONObject task = tasks.optJSONObject(i);
                if (task == null || "Done".equals(task.optString("status"))) continue;
                taskRow(body, task);
                shown++;
            }
        }
        if (shown == 0) empty(card(), "Your assigned work will appear here.");

        addSectionHeading("Objectives", "View all", () -> open("objectives"));
        JSONArray objectives = data.optJSONArray("objectives");
        if (objectives == null || objectives.length() == 0) empty(card(), "No objectives yet.");
        else for (int i = 0; i < objectives.length(); i++) objectiveRow(body, objectives.optJSONObject(i));

        addSectionHeading("Recent activity", "Open inbox", () -> open("inbox"));
        JSONArray alerts = data.optJSONArray("activity");
        if (alerts == null || alerts.length() == 0) empty(card(), "Team updates will appear here.");
        else for (int i = 0; i < Math.min(3, alerts.length()); i++) alertRow(body, alerts.optJSONObject(i));
    }

    private GradientDrawable workspaceHero() {
        GradientDrawable surface = new GradientDrawable(
                GradientDrawable.Orientation.TL_BR, new int[]{FOREST, 0xff22584d});
        return surface;
    }

    private void workspaceShortcut(LinearLayout parent, String name, String detail, String icon, String path) {
        LinearLayout link = row();
        link.setMinimumHeight(dp(58));
        link.setPadding(dp(6), dp(5), dp(6), dp(5));
        link.setBackground(pressable(WHITE, 0x220e695a));
        link.setFocusable(true);
        FrameLayout badge = new FrameLayout(this);
        badge.setBackground(bg(PALE));
        badge.addView(new WorkspaceIcon(this, icon, GREEN), new FrameLayout.LayoutParams(dp(21), dp(21), Gravity.CENTER));
        link.addView(badge, lp(38, 38));
        LinearLayout labels = col();
        labels.setPaddingRelative(dp(12), 0, dp(10), 0);
        labels.addView(txt(name, 15, INK, true));
        labels.addView(txt(detail, 12, MUTED, false));
        link.addView(labels, new LinearLayout.LayoutParams(0, -2, 1));
        link.addView(new WorkspaceIcon(this, "next", GREEN), lp(18, 18));
        parent.addView(link, lp(-1, -2));
        link.setOnClickListener(view -> openBusiness(path));
    }

    private void addMetric(LinearLayout parent, String name, JSONObject data, String key, int color) {
        LinearLayout tile = col();
        tile.setBackground(outline(color));
        tile.setPadding(dp(10), dp(10), dp(8), dp(12));
        tile.addView(txt(String.valueOf(data == null ? 0 : data.optInt(key)), 25, INK, true));
        tile.addView(txt(name, 11, MUTED, true));
        LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(0, -2, 1);
        if (parent.getChildCount() > 0) params.leftMargin = dp(6);
        parent.addView(tile, params);
    }

    private void addSectionHeading(String title, String link, Runnable callback) {
        LinearLayout header = row();
        TextView heading = txt(title, 19, INK, true);
        ViewCompat.setAccessibilityHeading(heading, true);
        header.addView(heading, new LinearLayout.LayoutParams(0, -2, 1));
        Button button = action(link, callback);
        styleFilter(button, false);
        header.addView(button, lp(-2, -2));
        LinearLayout.LayoutParams params = lp(-1, -2);
        params.bottomMargin = dp(8);
        body.addView(header, params);
    }
    private String first(String name){String[] s=name.trim().split("\\s+");return s.length==0?name:s[0];}
    private void empty(LinearLayout parent,String message){TextView e=txt(message,13,MUTED,false);e.setPadding(0,dp(8),0,dp(5));parent.addView(e);}
    private static final ZoneId INDIA_TIME = ZoneId.of("Asia/Kolkata");

    private String displayIndiaTime(String utc) {
        try {
            return LocalDateTime.parse(utc.replace(' ', 'T')).atOffset(ZoneOffset.UTC)
                    .atZoneSameInstant(INDIA_TIME).format(DateTimeFormatter.ofPattern("d MMM uuuu, h:mm a", Locale.ENGLISH)) + " IST";
        } catch (DateTimeException error) {
            return utc;
        }
    }

    private String displayDate(String iso) {
        try { return LocalDate.parse(iso).format(DateTimeFormatter.ofPattern("d MMM uuuu", Locale.ENGLISH)); }
        catch (DateTimeException error) { return iso; }
    }

    private Button dateInput(LinearLayout form, String label, String initial) {
        LocalDate date;
        try { date = LocalDate.parse(initial); }
        catch (DateTimeException error) { date = LocalDate.now(INDIA_TIME); }
        Button field = new Button(this);
        field.setAllCaps(false);
        field.setMinHeight(dp(48));
        field.setTag(date);
        field.setText(label + " · " + displayDate(date.toString()));
        field.setOnClickListener(view -> {
            LocalDate selected = (LocalDate) field.getTag();
            new DatePickerDialog(this, (dialog, year, month, day) -> {
                LocalDate chosen = LocalDate.of(year, month + 1, day);
                field.setTag(chosen);
                field.setText(label + " · " + displayDate(chosen.toString()));
            }, selected.getYear(), selected.getMonthValue() - 1, selected.getDayOfMonth()).show();
        });
        form.addView(field, lp(-1, -2));
        return field;
    }

    private void objectiveRow(LinearLayout parent, JSONObject objective) {
        LinearLayout card = inlineCard(parent);
        Button link = action(objective.optString("title"), () -> {
            objectiveId = objective.optInt("id");
            open("objective");
        });
        link.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
        card.addView(link, lp(-1, -2));
        card.addView(txt(objective.optString("owner_name") + " · Due " + displayDate(objective.optString("due")), 12, MUTED, false));
    }

    private void taskRow(LinearLayout parent, JSONObject task) {
        LinearLayout card = inlineCard(parent);
        Button link = action(task.optString("title"), () -> {
            objectiveId = task.optInt("objective");
            open("objective");
        });
        link.setGravity(Gravity.START | Gravity.CENTER_VERTICAL);
        card.addView(link, lp(-1, -2));
        String details = task.optString("objective_title") + " · Due " + displayDate(task.optString("due")) + " · " + task.optString("status");
        card.addView(txt(details, 12, MUTED, false));
    }
    private void objectives(JSONObject d){title("Targets","Objectives","Measurable outcomes and deadlines across your reporting line.");addAction("＋  Create objective",()->createObjective());JSONArray items=d.optJSONArray("items");if(items==null||items.length()==0){LinearLayout c=card();empty(c,"Create a measurable objective and assign an accountable owner.");return;}for(int i=0;i<items.length();i++){JSONObject o=items.optJSONObject(i);LinearLayout c=card();objectiveRow(c,o);int achieved=o.optInt("achieved"),target=Math.max(1,o.optInt("target"));TextView measure=txt(achieved+" / "+o.optInt("target")+" "+o.optString("unit")+"   ·   "+o.optString("owner_name"),12,MUTED,false);c.addView(measure);ProgressBar p=new ProgressBar(this,null,android.R.attr.progressBarStyleHorizontal);p.setMax(target);p.setProgress(achieved);p.setProgressTintList(android.content.res.ColorStateList.valueOf(GREEN));LinearLayout.LayoutParams pp=lp(-1,7);pp.topMargin=dp(7);c.addView(p,pp);}}
    private void createObjective() { objectiveEditor(null); }

    private void objectiveEditor(JSONObject existing) {
        boolean editing = existing != null;
        LinearLayout fieldsPanel = col();
        fieldsPanel.setPadding(dp(20), dp(18), dp(20), dp(18));
        fieldsPanel.setBackgroundColor(CANVAS);
        fieldsPanel.addView(txt(editing ? "Edit objective" : "Create objective", 25, INK, true));
        TextView help = txt("Assign responsibility, define success, and set a deadline.", 14, MUTED, false);
        help.setPadding(0, dp(4), 0, dp(10));
        fieldsPanel.addView(help);
        EditText name = formField(fieldsPanel, "Objective title", "e.g. Close 10 renewals",
                editing ? existing.optString("title") : "", InputType.TYPE_CLASS_TEXT, 180);
        formCaption(fieldsPanel, "Employee or owner");
        Spinner owner = memberPicker(fieldsPanel, currentData.optJSONArray("people"),
                editing ? existing.optInt("owner") : user().optInt("id"));
        owner.setBackground(outline(WHITE));
        owner.setContentDescription("Employee or owner");
        EditText quantity = formField(fieldsPanel, "Target quantity", "e.g. 10",
                editing ? existing.optString("target") : "", InputType.TYPE_CLASS_NUMBER, 10);
        EditText unit = formField(fieldsPanel, "Measurement unit", "e.g. renewals",
                editing ? existing.optString("unit") : "", InputType.TYPE_CLASS_TEXT, 50);
        formCaption(fieldsPanel, "Deadline");
        Button due = dateInput(fieldsPanel, "Choose date", editing ? existing.optString("due") : "");
        TextView error = txt("", 13, 0xffa53632, true);
        error.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        fieldsPanel.addView(error);

        ScrollView content = new ScrollView(this);
        content.addView(fieldsPanel);
        AlertDialog dialog = new AlertDialog.Builder(this).setView(content).create();
        LinearLayout controls = row();
        Button cancel = action("Cancel", dialog::dismiss);
        cancel.setTextColor(GREEN);
        cancel.setBackground(pressable(PALE, 0x240b4d47));
        controls.addView(cancel, new LinearLayout.LayoutParams(0, -2, 1));
        Button save = action(editing ? "Save objective" : "Create objective", () -> {});
        LinearLayout.LayoutParams saveLayout = new LinearLayout.LayoutParams(0, -2, 2);
        saveLayout.setMarginStart(dp(8));
        controls.addView(save, saveLayout);
        fieldsPanel.addView(controls, lp(-1, -2));
        save.setOnClickListener(view -> {
            String title = name.getText().toString().trim();
            String measurement = unit.getText().toString().trim();
            String target = quantity.getText().toString();
            if (title.isEmpty()) { name.setError("Enter a title"); name.requestFocus(); return; }
            try { if (Integer.parseInt(target) <= 0) throw new NumberFormatException(); }
            catch (NumberFormatException invalid) { quantity.setError("Enter a positive quantity"); quantity.requestFocus(); return; }
            if (measurement.isEmpty()) { unit.setError("Enter a unit"); unit.requestFocus(); return; }

            Map<String, String> request = fields(editing ? "edit_goal" : "objective");
            if (editing) request.put("objective", existing.optString("id"));
            request.put("title", title);
            request.put("owner", String.valueOf(selectedMember(owner)));
            request.put("target", target);
            request.put("unit", measurement);
            request.put("due", due.getTag().toString());
            save.setEnabled(false);
            error.setText("");
            hideKeyboard(name);
            post(request, () -> { dialog.dismiss(); fetch(currentView, false); }, message -> {
                error.setText(message);
                save.setEnabled(true);
            });
        });
        dialog.show();
        dialog.getWindow().setBackgroundDrawableResource(android.R.color.transparent);
        dialog.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
                | WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_HIDDEN);
    }

    private void formCaption(LinearLayout panel, String label) {
        TextView caption = txt(label, 13, INK, true);
        caption.setPadding(0, dp(10), 0, dp(5));
        panel.addView(caption);
    }

    private EditText formField(LinearLayout panel, String label, String placeholder, String value, int type, int length) {
        formCaption(panel, label);
        EditText input = new EditText(this);
        input.setSingleLine(true);
        input.setInputType(type);
        input.setFilters(new android.text.InputFilter[]{new android.text.InputFilter.LengthFilter(length)});
        input.setContentDescription(label);
        input.setHint(placeholder);
        input.setText(value);
        input.setMinHeight(dp(48));
        input.setTextSize(16);
        input.setTextColor(INK);
        input.setHintTextColor(MUTED);
        applyTypography(input, 500);
        input.setPadding(dp(13), dp(8), dp(13), dp(8));
        input.setBackground(outline(WHITE));
        panel.addView(input, lp(-1, -2));
        return input;
    }
    private void tasks(JSONObject data) {
        title("My work", "Tasks", "Filter your work or find a task by name.");
        EditText search = formField(body, "Search tasks", "Task, objective or teammate", taskSearch,
                InputType.TYPE_CLASS_TEXT, 100);
        LinearLayout filters = col();
        LinearLayout.LayoutParams filtersLayout = lp(-1, -2);
        filtersLayout.topMargin = dp(12);
        body.addView(filters, filtersLayout);
        Runnable applySearch = () -> {
            taskSearch = search.getText().toString().trim();
            hideKeyboard(search);
            goToPage("tasks", 1);
        };
        search.setImeOptions(android.view.inputmethod.EditorInfo.IME_ACTION_SEARCH);
        search.setOnEditorActionListener((field, actionId, event) -> {
            if (actionId != android.view.inputmethod.EditorInfo.IME_ACTION_SEARCH) return false;
            applySearch.run();
            return true;
        });
        addInlineAction(body, "Apply search", applySearch);
        String[] names = {"Open", "Today", "Overdue", "Urgent", "Blocked", "Done", "All"};
        drawFilters(filters, names, taskFilter, name -> {
            taskFilter = name;
            applySearch.run();
        });
        JSONArray items = data.optJSONArray("items");
        if (items == null || items.length() == 0) {
            empty(card(), "Nothing matches this filter. Try another status or search term.");
            return;
        }
        for (int i = 0; i < items.length(); i++) taskCard(body, items.optJSONObject(i));
    }

    private void addDiscussionButton(LinearLayout parent, JSONObject task) {
        LinearLayout.LayoutParams layout = lp(-1, 48);
        layout.topMargin = dp(8);
        parent.addView(action("Task discussion", () -> {
            discussionTaskId = task.optInt("id");
            discussionReturnView = currentView;
            open("task_discussion");
        }), layout);
    }

    private void taskDiscussion(JSONObject data) {
        JSONObject task = data.optJSONObject("task");
        if (task == null) return;
        title("Task discussion", task.optString("title"),
                task.optString("priority", "Normal") + " priority · Due " + displayDate(task.optString("due")));
        if (!task.isNull("instructions")) label(task.optString("instructions"), 15);
        addAction("Refresh discussion", () -> fetch("task_discussion", false));
        JSONArray comments = data.optJSONArray("comments");
        if (comments == null || comments.length() == 0) empty(card(), "No comments yet.");
        for (int i = 0; comments != null && i < comments.length(); i++) {
            JSONObject comment = comments.optJSONObject(i);
            if (comment == null) continue;
            LinearLayout item = card();
            item.addView(txt(comment.optString("author_name"), 14, GREEN, true));
            item.addView(txt(comment.optString("body"), 15, INK, false));
            item.addView(txt(displayIndiaTime(comment.optString("created")), 12, MUTED, false));
        }
        if (data.optBoolean("readOnly")) return;
        EditText comment = edit("Add a comment", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        addAction("Post comment", () -> {
            String message = comment.getText().toString().trim();
            if (message.isEmpty()) {
                comment.setError("Enter a comment.");
                return;
            }
            Map<String, String> form = fields("task_comment");
            form.put("task", String.valueOf(discussionTaskId));
            form.put("body", message);
            hideKeyboard(comment);
            post(form, null);
        });
    }

    private void taskCard(LinearLayout parent, JSONObject task) {
        LinearLayout tile = inlineCard(parent);
        tile.addView(txt(task.optString("title"), 17, INK, true));
        tile.addView(txt(task.optString("objective_title") + " · " + task.optString("priority", "Normal"), 13, MUTED, false));
        LinearLayout metadata = row();
        metadata.addView(txt("Due " + displayDate(task.optString("due")), 13, MUTED, false),
                new LinearLayout.LayoutParams(0, -2, 1));
        metadata.addView(txt(task.optString("status"), 12, GREEN, true));
        tile.addView(metadata);
        addActionGroup(tile, action("Open objective", () -> {
            objectiveId = task.optInt("objective");
            open("objective");
        }), secondaryAction("Update status", () -> chooseStatus(task)));
        addDiscussionButton(tile, task);
    }
    private void chooseStatus(JSONObject t){String[] states={"Planned","In progress","Blocked","Done"};new AlertDialog.Builder(this).setTitle("Update task").setItems(states,(d,n)->{Map<String,String>f=fields("status");f.put("objective",t.optString("objective"));f.put("task",t.optString("id"));f.put("status",states[n]);post(f,null);}).show();}
    private void objective(JSONObject d){JSONObject o=d.optJSONObject("item");if(o==null){title("Targets","Objective unavailable","Refresh the workspace and try again.");return;}title("Objective",o.optString("title"),o.optString("owner_name")+" · Due "+displayDate(o.optString("due")));LinearLayout progress=card();progress.addView(txt("Progress   "+o.optString("achieved")+" / "+o.optString("target")+" "+o.optString("unit"),18,INK,true));ProgressBar bar=new ProgressBar(this,null,android.R.attr.progressBarStyleHorizontal);bar.setMax(Math.max(1,o.optInt("target")));bar.setProgress(o.optInt("achieved"));bar.setProgressTintList(android.content.res.ColorStateList.valueOf(GREEN));progress.addView(bar,lp(-1,8));if(d.optBoolean("canManage")){addAction("Edit objective",()->editObjective(o));addAction("Record progress",()->recordProgress(o));addAction("Assign a task",()->assignTask(o));}
        LinearLayout tasks=card();tasks.addView(txt("Tasks",18,INK,true));objectivePager(tasks,d,"tasks_page");JSONArray ta=d.optJSONArray("tasks");if(ta==null||ta.length()==0)empty(tasks,"No tasks on this objective yet.");else for(int i=0;i<ta.length();i++){JSONObject t=ta.optJSONObject(i);LinearLayout c=inlineCard(tasks);c.addView(txt(t.optString("title"),15,INK,true));c.addView(txt(t.optString("owner_name")+" · "+t.optString("status")+" · "+t.optString("due")+" · "+t.optString("priority","Normal"),12,MUTED,false));if(d.optBoolean("canManage"))c.addView(action("Edit task details",()->taskEditor(o,t)));if(d.optBoolean("canManage")||t.optInt("owner")==user().optInt("id"))c.addView(action("Change status",()->chooseStatus(t)));addDiscussionButton(c,t); }
        LinearLayout docs=card();docs.addView(txt("Documents & reviews",18,INK,true));objectivePager(docs,d,"docs_page");JSONArray da=d.optJSONArray("documents");addInlineAction(docs,"＋  Upload a document",()->pickUpload(0,""));if(da==null||da.length()==0)empty(docs,"Objective files and review decisions appear here.");else for(int i=0;i<da.length();i++){JSONObject f=da.optJSONObject(i);LinearLayout c=inlineCard(docs);c.addView(txt(f.optString("title"),15,INK,true));c.addView(txt(f.optString("filename")+" · "+f.optString("review"),12,MUTED,false));if(!f.optString("feedback").isEmpty())c.addView(txt("Reviewer: "+f.optString("feedback"),12,MUTED,false));LinearLayout documentActions=row();c.addView(documentActions);if(f.has("version_id")){Button a=action("Download",()->download("/?p=file&id="+f.optInt("version_id"),f.optString("filename")));documentActions.addView(a,lp(-2,38));if(d.optBoolean("canManage")){Button review=action("Review",()->reviewDocument(f));LinearLayout.LayoutParams vp=lp(-2,38);vp.leftMargin=dp(7);documentActions.addView(review,vp);}}Button revision=action("Upload revision",()->pickUpload(f.optInt("id"),f.optString("title")));LinearLayout.LayoutParams rp=lp(-2,38);rp.leftMargin=dp(7);documentActions.addView(revision,rp);}
        LinearLayout history=card();history.addView(txt("Progress history",18,INK,true));objectivePager(history,d,"progress_page");JSONArray updates=d.optJSONArray("updates");if(updates==null||updates.length()==0)empty(history,"No progress updates recorded yet.");else for(int i=0;i<updates.length();i++){JSONObject u=updates.optJSONObject(i);LinearLayout c=inlineCard(history);c.addView(txt(u.optString("amount")+" · "+u.optString("author_name"),14,INK,true));c.addView(txt(u.optString("note")+" · "+displayIndiaTime(u.optString("created")),12,MUTED,false));}}
    private void recordProgress(JSONObject o){LinearLayout f=col();EditText amount=new EditText(this);amount.setHint("Total achieved");amount.setInputType(InputType.TYPE_CLASS_NUMBER);f.addView(amount);EditText note=new EditText(this);note.setHint("What changed?");f.addView(note);new AlertDialog.Builder(this).setTitle("Record progress").setView(f).setNegativeButton("Cancel",null).setPositiveButton("Save",(d,w)->{Map<String,String>x=fields("update");x.put("objective",String.valueOf(objectiveId));x.put("amount",amount.getText().toString());x.put("note",note.getText().toString());post(x,null);}).show();}
    private void editObjective(JSONObject objective) { objectiveEditor(objective); }
    private void reviewDocument(JSONObject file){LinearLayout f=col();Spinner decision=new Spinner(this);decision.setAdapter(new ArrayAdapter<>(this,android.R.layout.simple_spinner_dropdown_item,new String[]{"Approved","Changes requested"}));f.addView(decision);EditText feedback=new EditText(this);feedback.setHint("Reviewer feedback");feedback.setMinLines(2);f.addView(feedback);new AlertDialog.Builder(this).setTitle("Review document").setView(f).setNegativeButton("Cancel",null).setPositiveButton("Save review",(dialog,which)->{Map<String,String>x=fields("review");x.put("objective",String.valueOf(objectiveId));x.put("version",file.optString("version_id"));x.put("review",decision.getSelectedItem().toString());x.put("feedback",feedback.getText().toString());post(x,null);}).show();}
    private Spinner memberPicker(LinearLayout parent,JSONArray people,int selected){List<String> labels=new ArrayList<>();List<Integer> ids=new ArrayList<>();for(int i=0;people!=null&&i<people.length();i++){JSONObject person=people.optJSONObject(i);labels.add(person.optString("name")+" · "+person.optString("role"));ids.add(person.optInt("id"));}if(labels.isEmpty()){labels.add(user().optString("name"));ids.add(user().optInt("id"));}Spinner picker=new Spinner(this);picker.setAdapter(new ArrayAdapter<>(this,android.R.layout.simple_spinner_dropdown_item,labels));picker.setTag(ids);picker.setSelection(Math.max(0,ids.indexOf(selected)));parent.addView(picker,lp(-1,48));return picker;}
    @SuppressWarnings("unchecked") private int selectedMember(Spinner picker){List<Integer> ids=(List<Integer>)picker.getTag();return ids.get(Math.max(0,picker.getSelectedItemPosition()));}
    private void assignTask(JSONObject objective) {
        taskEditor(objective, null);
    }

    private void taskEditor(JSONObject objective, JSONObject task) {
        boolean editing = task != null;
        LinearLayout form = col();
        form.setPadding(dp(20), dp(18), dp(20), dp(20));
        ScrollView dialogBody = new ScrollView(this);
        dialogBody.addView(form);
        AlertDialog dialog = new AlertDialog.Builder(this).setView(dialogBody).create();
        dialogHeading(form, editing ? "Edit task" : "Assign a task", dialog);

        EditText name = formField(form, "Task title", "e.g. Confirm renewal pricing",
                editing ? task.optString("title") : "", InputType.TYPE_CLASS_TEXT, 180);
        EditText instructions = formField(form, "Instructions (optional)", "What does the assignee need to know?",
                editing && !task.isNull("instructions") ? task.optString("instructions") : "",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE, 4000);
        instructions.setSingleLine(false);
        instructions.setMinLines(2);
        instructions.setMaxLines(4);

        Spinner owner = null;
        if (!editing) {
            formCaption(form, "Assigned to");
            JSONArray assignees = currentData.optJSONArray("taskAssignees");
            if (assignees == null) assignees = currentData.optJSONArray("people");
            owner = memberPicker(form, assignees, objective.optInt("owner"));
            owner.setBackground(outline(WHITE));
            owner.setContentDescription("Assigned to");
        }
        Spinner assignee = owner;
        formCaption(form, "Due date");
        Button due = dateInput(form, "Choose date", editing ? task.optString("due") : objective.optString("due"));

        String[] priorities = {"Low", "Normal", "High", "Urgent"};
        formCaption(form, "Priority");
        Spinner priority = new Spinner(this);
        priority.setContentDescription("Task priority");
        priority.setBackground(outline(WHITE));
        priority.setAdapter(new ArrayAdapter<>(this, android.R.layout.simple_spinner_dropdown_item, priorities));
        int selectedPriority = Arrays.asList(priorities).indexOf(editing ? task.optString("priority") : "Normal");
        priority.setSelection(selectedPriority >= 0 ? selectedPriority : 1);
        form.addView(priority, lp(-1, 48));

        TextView error = txt("", 13, 0xffa53632, true);
        error.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        form.addView(error);
        Button save = action(editing ? "Save task" : "Assign task", () -> {});
        form.addView(save, lp(-1, -2));
        save.setOnClickListener(view -> {
            String title = name.getText().toString().trim();
            if (title.isEmpty()) { name.setError("Enter a task title"); name.requestFocus(); return; }
            Map<String, String> request = fields(editing ? "edit_task" : "task");
            request.put("objective", objective.optString("id"));
            request.put("title", title);
            request.put("instructions", instructions.getText().toString());
            request.put("due", due.getTag().toString());
            request.put("priority", priorities[priority.getSelectedItemPosition()]);
            if (editing) request.put("task", task.optString("id"));
            else request.put("owner", String.valueOf(selectedMember(assignee)));
            save.setEnabled(false);
            error.setText("");
            hideKeyboard(name);
            post(request, () -> { dialog.dismiss(); fetch(currentView, false); }, message -> {
                save.setEnabled(true);
                error.setText(message);
            });
        });
        showWorkspaceDialog(dialog, Gravity.CENTER);
    }
    private void addInlineAction(LinearLayout parent,String label,Runnable callback){Button b=action(label,callback);LinearLayout.LayoutParams p=lp(-2,40);p.topMargin=dp(8);p.bottomMargin=dp(9);parent.addView(b,p);}
    private void pickUpload(int document,String title){uploadFields=fields("upload");uploadFields.put("objective",String.valueOf(objectiveId));uploadFields.put("document",String.valueOf(document));if(document==0){EditText name=new EditText(this);name.setHint("Document title");new AlertDialog.Builder(this).setTitle("Upload a document").setView(name).setNegativeButton("Cancel",null).setPositiveButton("Choose file",(d,w)->{uploadFields.put("title",name.getText().toString());chooseFile();}).show();}else chooseFile();}
    private void chooseFile(){try{startActivityForResult(new Intent(Intent.ACTION_OPEN_DOCUMENT).setType("*/*").addCategory(Intent.CATEGORY_OPENABLE),41);}catch(ActivityNotFoundException e){toast("No file picker is available.");}}
    private void sendUpload(Uri uri,Map<String,String> fields){io.execute(()->{HttpURLConnection c=null;try{c=NativeAlerts.open("/",cookie());c.setRequestMethod("POST");c.setDoOutput(true);String boundary="Azenta"+UUID.randomUUID().toString().replace("-","");c.setRequestProperty("Content-Type","multipart/form-data; boundary="+boundary);try(DataOutputStream out=new DataOutputStream(c.getOutputStream())){Map<String,String> data=new LinkedHashMap<>(fields);data.put("csrf",currentData.optString("csrf"));for(Map.Entry<String,String> e:data.entrySet()){out.writeBytes("--"+boundary+"\r\nContent-Disposition: form-data; name=\""+e.getKey()+"\"\r\n\r\n");out.write(e.getValue().getBytes(StandardCharsets.UTF_8));out.writeBytes("\r\n");}String filename="document";try(Cursor cur=getContentResolver().query(uri,new String[]{OpenableColumns.DISPLAY_NAME},null,null,null)){if(cur!=null&&cur.moveToFirst())filename=cur.getString(0);}out.writeBytes("--"+boundary+"\r\nContent-Disposition: form-data; name=\"file\"; filename=\""+filename.replaceAll("[^A-Za-z0-9._ -]","_")+"\"\r\nContent-Type: application/octet-stream\r\n\r\n");try(InputStream in=getContentResolver().openInputStream(uri)){byte[] b=new byte[8192];int n,total=0;while((n=in.read(b))!=-1){total+=n;if(total>8388608)throw new IOException("File exceeds 8 MB");out.write(b,0,n);}}out.writeBytes("\r\n--"+boundary+"--\r\n");}int status=c.getResponseCode();InputStream response=status>=400?c.getErrorStream():c.getInputStream();if(response!=null)NativeAlerts.read(response);c.disconnect();runOnUiThread(()->{if(status==303){toast("Document uploaded.");fetch("objective",false);}else toast(status==422?"Upload failed. Choose a file under 8 MB.":"Upload could not complete.");});}catch(Exception e){if(c!=null)c.disconnect();runOnUiThread(()->toast("Upload failed. Check the file and connection."));}});}
    @Override protected void onActivityResult(int request,int result,Intent data){super.onActivityResult(request,result,data);
        if (request == ALLOW_INSTALL) {
            Intent installer = pendingInstaller;
            pendingInstaller = null;
            if (installer != null && getPackageManager().canRequestPackageInstalls()) installUpdate(installer);
            return;
        }
        if(request==41&&result==RESULT_OK&&data!=null&&data.getData()!=null&&uploadFields!=null){uploadUri=data.getData();sendUpload(uploadUri,uploadFields);}}
    private void inbox(JSONObject data) {
        int unread = data.optInt("unread");
        title("Inbox", "Activity", unread + " unread");
        LinearLayout filters = col();
        body.addView(filters, lp(-1, -2));
        drawFilters(filters, new String[]{"All", "Unread"}, unreadOnly ? "Unread" : "All", filter -> {
            unreadOnly = "Unread".equals(filter);
            goToPage("inbox", 1);
        });
        JSONObject categories = data.optJSONObject("categories");
        if (categories != null) {
            Map<String,String> options = new LinkedHashMap<>();
            options.put("", "All categories");
            categories.keys().forEachRemaining(key -> options.put(key, categories.optString(key)));
            List<String> keys = new ArrayList<>(options.keySet());
            selector(body, "Notification category", options.getOrDefault(inboxCategory, "All categories"), "inbox", () ->
                    showChoices("Notification category", new ArrayList<>(options.values()), null, keys.indexOf(inboxCategory), index -> {
                        if (!inboxCategory.equals(keys.get(index))) {
                            inboxCategory = keys.get(index);
                            goToPage("inbox", 1);
                        }
                    }));
        }
        Button preferences = action("Notification preferences", () -> openBusiness("/?p=notifications"));
        styleFilter(preferences, false);
        if (unread > 0) spacedActions(body, preferences, action("Mark all as read", () -> post(fields("read_all_alerts"), null)));
        else spacedActions(body, preferences);
        JSONObject pagination = data.optJSONObject("pagination");
        if (pagination != null) paginationBar(body, "inbox", "inbox", pagination);
        JSONArray items = data.optJSONArray("items");
        if (items == null || items.length() == 0) {
            empty(card(), unreadOnly ? "You’re caught up." : "No activity yet.");
            return;
        }
        for (int i = 0; i < items.length(); i++) alertRow(body, items.optJSONObject(i));
    }

    private void alertRow(LinearLayout parent, JSONObject alert) {
        if (alert == null) return;
        boolean unread = alert.isNull("read_at");
        LinearLayout tile = row();
        tile.setMinimumHeight(dp(64));
        tile.setPadding(dp(14), dp(10), dp(12), dp(10));
        tile.setBackground(pressable(unread ? PALE : WHITE, 0x220e695a));
        View indicator = new View(this);
        indicator.setBackground(bg(unread ? GREEN : LINE));
        LinearLayout.LayoutParams indicatorLayout = lp(4, 30);
        indicatorLayout.setMarginEnd(dp(11));
        tile.addView(indicator, indicatorLayout);
        LinearLayout label = col();
        label.addView(txt(alert.optString("kind"), 15, INK, true));
        String detail = alert.optString("detail");
        if (!detail.isEmpty()) label.addView(txt(detail, 13, INK, false));
        label.addView(txt(displayIndiaTime(alert.optString("created")) + (unread ? " · Unread" : ""), 12, MUTED, false));
        tile.addView(label, new LinearLayout.LayoutParams(0, -2, 1));
        tile.addView(new WorkspaceIcon(this, "next", GREEN), lp(20, 20));
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.bottomMargin = dp(8);
        parent.addView(tile, layout);
        tile.setFocusable(true);
        tile.setOnClickListener(view -> {
            Map<String, String> request = fields("read_alert");
            request.put("alert", alert.optString("id"));
            post(request, () -> openDestination(alert.optString("destination")));
        });
    }
    private static boolean isUpdateDestination(String destination) {
        return destination != null && destination.startsWith("/?")
                && "app_update".equals(Uri.parse(destination).getQueryParameter("p"));
    }

    private void openBusiness(String path) {
        startActivity(new Intent(this, BusinessActivity.class).putExtra("path", path));
    }

    private void openDestination(String destination) {
        if (BusinessActivity.supports(destination)) openBusiness(destination);
        else if (isUpdateDestination(destination)) checkUpdate(true);
        else open(destinationView(destination));
    }

    private String destinationView(String destination) {
        if (destination == null || !destination.startsWith("/?")) return "home";
        Uri uri = Uri.parse(destination);
        String page = uri.getQueryParameter("p");
        int id = 0;
        String rawId = uri.getQueryParameter("id");
        if (rawId != null) {
            try {
                id = Math.max(0, Integer.parseInt(rawId));
            } catch (NumberFormatException ignored) {
                return "home";
            }
        }
        if ("chat".equals(page)) {
            chatPeer = id;
            return "chat";
        }
        if ("objective".equals(page) && id > 0) {
            objectiveId = id;
            return "objective";
        }
        if ("task_discussion".equals(page) && id > 0) {
            discussionTaskId = id;
            discussionReturnView = "tasks";
            return "task_discussion";
        }
        if ("meetings".equals(page)) {
            meetingFocusId = id;
            listPages.put("meetings", 1);
            return "meetings";
        }
        return switch (page == null ? "" : page) {
            case "team", "account" -> page;
            case "activity" -> "inbox";
            default -> "home";
        };
    }
    private void chat(JSONObject data) {
        chatGeneration++;
        chatPageLoading = false;
        chatRefreshQueued = false;
        firstMessage = 0;
        lastMessage = 0;
        int peer = chatPeer;
        chatHeader.removeAllViews();
        chatHeader.setVisibility(View.VISIBLE);
        List<String> labels = new ArrayList<>();
        List<String> descriptions = new ArrayList<>();
        List<Integer> ids = new ArrayList<>();
        labels.add("Workspace chat");
        descriptions.add("Everyone in this workspace");
        ids.add(0);
        JSONArray directory = data.optJSONArray("directory");
        for (int i = 0; directory != null && i < directory.length(); i++) {
            JSONObject person = directory.optJSONObject(i);
            if (person == null) continue;
            labels.add(person.optString("name"));
            descriptions.add("Direct message · " + person.optString("role"));
            ids.add(person.optInt("id"));
        }
        selector(chatHeader, peer == 0 ? "Conversation" : "Direct message",
                peer == 0 ? "Workspace chat" : data.optString("peerName"), "chat", () ->
                showChoices("Switch conversation", labels, descriptions, ids.indexOf(peer), position -> {
                int selected = ids.get(position);
                if (selected != chatPeer) {
                    chatPeer = selected;
                    listPages.put("chat", 1);
                    open("chat");
                }
            }));
        Button files = action("Conversation files", () -> openBusiness("/?p=chat_files&id=" + peer));
        styleFilter(files, false);
        LinearLayout.LayoutParams filesLayout = lp(-1, -2);
        filesLayout.topMargin = dp(6);
        chatHeader.addView(files, filesLayout);
        earlierMessages = action("Load earlier messages", () -> fetchChatPage(true));
        body.addView(earlierMessages, lp(-1, -2));
        JSONObject pagination = data.optJSONObject("pagination");
        if (pagination != null) paginationBar(chatHeader, "chat", "chat", pagination);
        earlierMessages.setVisibility(pagination == null && data.optBoolean("hasMore") ? View.VISIBLE : View.GONE);
        chatMessages = col();
        body.addView(chatMessages, lp(-1, -2));
        appendMessages(data.optJSONArray("messages"), false);
        if (lastMessage == 0) empty(chatMessages, "No messages in this conversation yet.");
        if (listPages.getOrDefault("chat", 1) == 1) buildComposer(peer, data.optBoolean("readOnly"));
        scroll.post(() -> scroll.fullScroll(View.FOCUS_DOWN));
    }

    private void buildComposer(int peer, boolean readOnly) {
        chatComposer.removeAllViews();
        chatComposer.setVisibility(View.VISIBLE);
        LinearLayout controls = row();
        controls.setBackground(outline(WHITE));
        controls.setPadding(dp(8), dp(7), dp(8), dp(7));
        chatComposer.addView(controls, lp(-1, -2));
        if (readOnly) {
            controls.addView(txt("Your workspace is read-only.", 13, MUTED, false));
            return;
        }
        EditText input = new EditText(this);
        input.setHint("Write a message");
        input.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        input.setMinHeight(dp(48));
        input.setMaxLines(4);
        input.setTextSize(15);
        applyTypography(input, 550);
        input.setTextColor(INK);
        input.setHintTextColor(MUTED);
        input.setPadding(dp(12), dp(6), dp(12), dp(6));
        input.setBackground(outline(CANVAS));
        input.setText(chatDrafts.getOrDefault(peer, ""));
        input.addTextChangedListener(new android.text.TextWatcher() {
            @Override public void beforeTextChanged(CharSequence text, int start, int count, int after) {}
            @Override public void onTextChanged(CharSequence text, int start, int before, int count) {
                if (text.length() == 0) chatDrafts.remove(peer);
                else chatDrafts.put(peer, text.toString());
            }
            @Override public void afterTextChanged(android.text.Editable text) {}
        });
        controls.addView(input, new LinearLayout.LayoutParams(0, -2, 1));

        String session = cookie();
        Button send = action("Send", () -> {});
        PendingMessage pending = pendingMessages.get(peer);
        send.setEnabled(pending == null || !pending.sending);
        send.setOnClickListener(view -> {
            String message = input.getText().toString().trim();
            if (message.isEmpty()) return;
            PendingMessage previous = pendingMessages.get(peer);
            if (previous != null && previous.sending) return;
            PendingMessage attempt = previous != null && previous.body.equals(message) ? previous : new PendingMessage(message);
            attempt.sending = true;
            pendingMessages.put(peer, attempt);
            send.setEnabled(false);
            Map<String, String> request = fields("message");
            request.put("recipient", String.valueOf(peer));
            request.put("nonce", attempt.nonce);
            request.put("body", message);
            post(request, () -> {
                if (!Objects.equals(session, cookie())) return;
                pendingMessages.remove(peer, attempt);
                if (message.equals(chatDrafts.getOrDefault(peer, "").trim())) chatDrafts.remove(peer);
                if (currentView.equals("chat") && chatPeer == peer) {
                    EditText composer = chatComposer.findViewWithTag("message");
                    if (composer != null && message.equals(composer.getText().toString().trim())) composer.setText("");
                    View currentSend = chatComposer.findViewWithTag("send");
                    if (currentSend != null) currentSend.setEnabled(true);
                    fetchChatPage(false);
                }
            }, error -> {
                if (!Objects.equals(session, cookie())) return;
                attempt.sending = false;
                if (currentView.equals("chat") && chatPeer == peer) {
                    View currentSend = chatComposer.findViewWithTag("send");
                    if (currentSend != null) currentSend.setEnabled(true);
                    toast(error);
                }
            });
        });
        send.setTag("send");
        input.setTag("message");
        LinearLayout.LayoutParams sendLayout = lp(-2, -2);
        sendLayout.setMarginStart(dp(8));
        controls.addView(send, sendLayout);
    }

    private void appendMessages(JSONArray messages, boolean earlier) {
        if (messages == null || messages.length() == 0) return;
        if (lastMessage == 0) chatMessages.removeAllViews();
        int position = 0;
        for (int i = 0; i < messages.length(); i++) {
            JSONObject message = messages.optJSONObject(i);
            if (message == null) continue;
            long id = message.optLong("id");
            if (firstMessage == 0 || id < firstMessage) firstMessage = id;
            lastMessage = Math.max(lastMessage, id);
            boolean mine = message.optLong("author") == user().optLong("id");
            LinearLayout bubble = col();
            bubble.setPadding(dp(13), dp(10), dp(13), dp(10));
            bubble.setBackground(outline(mine ? PALE : WHITE));
            bubble.addView(txt(mine ? "You" : message.optString("author_name"), 12, GREEN, true));
            String text = message.optString("body");
            if (!text.isEmpty()) {
                TextView content = txt(text, 14, INK, false);
                content.setTextIsSelectable(true);
                bubble.addView(content);
            }
            if (!message.isNull("file_name")) {
                Button attachment = action(message.optString("file_name"), () -> openBusiness("/?p=chat_files&id=" + chatPeer));
                styleFilter(attachment, false);
                bubble.addView(attachment, lp(-1, -2));
            }
            bubble.addView(txt(displayIndiaTime(message.optString("created")), 11, MUTED, false));
            LinearLayout.LayoutParams layout = lp(-1, -2);
            layout.bottomMargin = dp(8);
            if (mine) layout.leftMargin = dp(32);
            else layout.rightMargin = dp(32);
            chatMessages.addView(bubble, earlier ? position++ : chatMessages.getChildCount(), layout);
        }
    }

    private void fetchChatPage(boolean earlier) {
        if (listPages.getOrDefault("chat", 1) > 1) return;
        if (navigating) return;
        if (!currentView.equals("chat") || !chatComposer.isShown() || chatMessages == null) return;
        if (chatPageLoading) {
            if (!earlier) chatRefreshQueued = true;
            return;
        }
        int generation = chatGeneration;
        String session = cookie();
        String path = "/?p=api&view=chat&delta=1&peer=" + chatPeer
                + (earlier ? "&before=" + firstMessage : "&after=" + lastMessage);
        chatPageLoading = true;
        io.execute(() -> {
            JSONObject page = null;
            int status = 0;
            HttpURLConnection connection = null;
            try {
                connection = NativeAlerts.open(path, session);
                status = connection.getResponseCode();
                if (status == 200) {
                    page = new JSONObject(NativeAlerts.read(connection.getInputStream()));
                }
            } catch (IOException | JSONException ignored) {
            } finally {
                if (connection != null) connection.disconnect();
            }
            JSONObject result = page;
            int responseStatus = status;
            runOnUiThread(() -> {
                if (generation != chatGeneration || !currentView.equals("chat") || isFinishing()) return;
                chatPageLoading = false;
                if (responseStatus == 401) {
                    fetch("chat", false);
                    return;
                }
                if (result != null) {
                    int oldHeight = body.getHeight();
                    int oldY = scroll.getScrollY();
                    boolean nearBottom = oldHeight - oldY - scroll.getHeight() < dp(72);
                    appendMessages(result.optJSONArray("messages"), earlier);
                    if (earlier) {
                        earlierMessages.setVisibility(result.optBoolean("hasMore") ? View.VISIBLE : View.GONE);
                        scroll.post(() -> scroll.scrollTo(0, oldY + Math.max(0, body.getHeight() - oldHeight)));
                    } else if (nearBottom) {
                        scroll.post(() -> scroll.scrollTo(0, body.getHeight()));
                    }
                } else if (earlier) {
                    toast("Could not load earlier messages.");
                }
                boolean catchUp = chatRefreshQueued || (!earlier && result != null && result.optBoolean("hasMore"));
                chatRefreshQueued = false;
                if (catchUp && resumed) fetchChatPage(false);
                else scheduleChatPoll();
            });
        });
    }

    private void scheduleChatPoll() {
        handler.removeCallbacks(pollChatTask);
        if (resumed && currentView.equals("chat")) handler.postDelayed(pollChatTask, 2500);
    }

    private final Runnable pollChatTask = () -> fetchChatPage(false);
    private void meetings(JSONObject data) {
        title("Team calendar", "Meetings", "Times shown in India Standard Time.");
        if (!data.optBoolean("readOnly")) addAction("Schedule meeting", this::createMeeting);
        List<JSONObject> items = new ArrayList<>();
        JSONArray entries = data.optJSONArray("items");
        for (int i = 0; entries != null && i < entries.length(); i++) {
            JSONObject meeting = entries.optJSONObject(i);
            if (meeting == null) continue;
            items.add(meeting);
            if (meeting.optInt("id") == data.optInt("focus")) showPastMeetings = pastMeeting(meeting);
        }
        LinearLayout filters = col();
        LinearLayout.LayoutParams filterLayout = lp(-1, -2);
        filterLayout.topMargin = dp(6);
        filterLayout.bottomMargin = dp(8);
        body.addView(filters, filterLayout);
        LinearLayout results = col();
        body.addView(results, lp(-1, -2));
        String[] tabs = {"Upcoming", "History"};
        drawFilters(filters, tabs, showPastMeetings ? "History" : "Upcoming", tab -> {
            showPastMeetings = "History".equals(tab);
            goToPage("meetings", 1);
        });
        for (JSONObject meeting : items) {
            if (pastMeeting(meeting) == showPastMeetings) meetingCard(results, data, meeting);
        }
        if (results.getChildCount() == 0) empty(inlineCard(results), showPastMeetings ? "No meetings in your history." : "No upcoming meetings.");
    }

    private boolean pastMeeting(JSONObject meeting) {
        if (meeting.optBoolean("cancelled")) return true;
        if (meeting.has("past")) return meeting.optInt("past") != 0 || meeting.optBoolean("past");
        try {
            return !LocalDateTime.parse(meeting.optString("starts").replace(' ', 'T'))
                    .plusMinutes(meeting.optInt("duration_minutes", 60)).toInstant(ZoneOffset.UTC).isAfter(Instant.now());
        } catch (DateTimeException error) {
            return false;
        }
    }

    private void meetingCard(LinearLayout list, JSONObject data, JSONObject meeting) {
        LinearLayout panel = inlineCard(list);
        TextView heading = txt(meeting.optString("title"), 19, INK, true);
        ViewCompat.setAccessibilityHeading(heading, true);
        panel.addView(heading);
        boolean past = pastMeeting(meeting);
        boolean cancelled = meeting.optBoolean("cancelled");
        String starts = displayIndiaTime(meeting.optString("starts"));
        panel.addView(txt(starts + " · " + meeting.optInt("duration_minutes", 60) + " min", 14, GREEN, true));
        panel.addView(txt("Hosted by " + meeting.optString("host_name"), 13, MUTED, false));
        String response = meeting.isNull("response") ? "" : meeting.optString("response", "");
        if (cancelled || !response.trim().isEmpty()) {
            TextView badge = txt(cancelled ? "Cancelled" : response, 12, cancelled ? 0xff8a3329 : FOREST, true);
            badge.setBackground(bg(cancelled ? 0xfffaebe7 : PALE));
            badge.setPadding(dp(9), dp(3), dp(9), dp(3));
            LinearLayout.LayoutParams layout = lp(-2, -2);
            layout.topMargin = dp(8);
            panel.addView(badge, layout);
        }
        meetingText(panel, "Agenda", meeting.optString("agenda"));
        meetingText(panel, "Minutes", meeting.optString("minutes"));
        if (!past && data.optBoolean("nativeCalling")) {
            meetingAction(panel, "Join Azenta call", () -> startActivity(new Intent(this, ConferenceActivity.class)
                    .putExtra("meeting", meeting.optInt("id")).putExtra("title", meeting.optString("title"))
                    .putExtra("session", cookie()).putExtra("csrf", data.optString("csrf"))));
        }
        String link = meeting.optString("url");
        if (!past && link.startsWith("https://")) {
            addActionGroup(panel, secondaryAction("Open external link", () -> {
                try { startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(link))); }
                catch (ActivityNotFoundException error) { toast("No app could open this meeting link."); }
            }));
        }
        Button calendar = secondaryAction("Add to calendar", () -> calendar(meeting));
        if (!past && !data.optBoolean("readOnly")) {
            addActionGroup(panel, secondaryAction(response.trim().isEmpty() ? "Respond" : "Change RSVP",
                    () -> chooseRsvp(meeting)), calendar);
        } else if (!cancelled) addActionGroup(panel, calendar);
        if (meeting.optBoolean("canManage")) {
            addActionGroup(panel, secondaryAction("Edit schedule", () -> editMeeting(meeting)),
                    secondaryAction("Cancel meeting", () -> confirmMeetingCancellation(meeting)));
        }
        if (meeting.optBoolean("canEditMinutes")) {
            addActionGroup(panel, secondaryAction("Edit minutes", () -> editMeetingMinutes(meeting)));
        }
        if (meeting.optInt("id") == data.optInt("focus")) {
            panel.setBackground(outline(PALE));
            panel.post(() -> {
                if ("meetings".equals(currentView) && currentData == data) {
                    scroll.smoothScrollTo(0, list.getTop() + panel.getTop());
                }
            });
        }
    }

    private void editMeetingMinutes(JSONObject meeting) {
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(12), dp(18), dp(16));
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, "Meeting minutes", dialog);
        ScrollView scroll = boundedScroll(.45f);
        LinearLayout form = col();
        EditText notes = meetingField(form, "Notes and decisions", "Add meeting minutes",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE, 8000);
        notes.setText(meeting.optString("minutes"));
        notes.setMinLines(4);
        scroll.addView(form);
        panel.addView(scroll, lp(-1, -2));
        Button save = action("Save minutes", () -> {});
        addActionGroup(panel, secondaryAction("Cancel", dialog::dismiss), save);
        save.setOnClickListener(view -> {
            save.setEnabled(false);
            Map<String,String> request = fields("minutes");
            request.put("meeting", meeting.optString("id"));
            request.put("minutes_revision", meeting.optString("minutesRevision"));
            request.put("minutes", notes.getText().toString());
            post(request, () -> {
                dialog.dismiss();
                toast("Meeting minutes saved.");
                meetingFocusId = meeting.optInt("id");
                if ("meetings".equals(currentView)) fetch("meetings", false);
            }, message -> {
                save.setEnabled(true);
                toast(message);
            });
        });
        showWorkspaceDialog(dialog, Gravity.BOTTOM);
        dialog.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
                | WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_HIDDEN);
    }

    private void confirmMeetingCancellation(JSONObject meeting) {
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(12), dp(18), dp(16));
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, "Cancel meeting", dialog);
        panel.addView(txt("Cancel “" + meeting.optString("title") + "” for the entire workspace?", 15, INK, false));
        Button confirm = action("Confirm cancellation", () -> {});
        addActionGroup(panel, secondaryAction("Keep meeting", dialog::dismiss), confirm);
        confirm.setOnClickListener(view -> {
            confirm.setEnabled(false);
            Map<String,String> request = fields("meeting_cancel");
            request.put("meeting", meeting.optString("id"));
            request.put("revision", meeting.optString("revision"));
            post(request, () -> {
                dialog.dismiss();
                toast("Meeting cancelled.");
                meetingFocusId = meeting.optInt("id");
                if ("meetings".equals(currentView)) fetch("meetings", false);
            }, message -> {
                confirm.setEnabled(true);
                toast(message);
            });
        });
        showWorkspaceDialog(dialog, Gravity.BOTTOM);
    }

    private void meetingText(LinearLayout panel, String label, String value) {
        if (value.trim().isEmpty()) return;
        TextView heading = txt(label, 13, FOREST, true);
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.topMargin = dp(10);
        panel.addView(heading, layout);
        panel.addView(txt(value, 14, INK, false));
    }

    private Button secondaryAction(String text, Runnable callback) {
        Button button = action(text, callback);
        button.setBackground(pressable(PALE, 0x240b4d47));
        button.setTextColor(FOREST);
        return button;
    }

    private void addActionGroup(LinearLayout panel, Button... controls) {
        boolean split = controls.length > 1 && getResources().getConfiguration().screenWidthDp >= 350
                && getResources().getConfiguration().fontScale <= 1.25f;
        LinearLayout group = split ? row() : col();
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.topMargin = dp(8);
        panel.addView(group, layout);
        for (Button button : controls) {
            LinearLayout.LayoutParams p = split ? new LinearLayout.LayoutParams(0, -2, 1) : lp(-1, -2);
            if (group.getChildCount() > 0) {
                if (split) p.setMarginStart(dp(8));
                else p.topMargin = dp(8);
            }
            group.addView(button, p);
        }
    }

    private void meetingAction(LinearLayout panel, String label, Runnable callback) {
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.topMargin = dp(8);
        panel.addView(action(label, callback), layout);
    }

    private void createMeeting() {
        editMeeting(null);
    }

    private void editMeeting(JSONObject meeting) {
        boolean editing = meeting != null;
        LocalDateTime suggested = LocalDateTime.now(INDIA_TIME).plusHours(1).withMinute(0).withSecond(0).withNano(0);
        if (editing) {
            try {
                suggested = LocalDateTime.parse(meeting.optString("starts").replace(' ', 'T'))
                        .atOffset(ZoneOffset.UTC).atZoneSameInstant(INDIA_TIME).toLocalDateTime();
            } catch (DateTimeException invalid) {
                toast("This meeting's start time is unavailable.");
                return;
            }
        }
        LocalDate[] date = {suggested.toLocalDate()};
        LocalTime[] time = {suggested.toLocalTime()};
        List<Integer> durations = new ArrayList<>(Arrays.asList(15, 30, 45, 60, 90, 120));
        int initialDuration = editing ? meeting.optInt("duration_minutes", 60) : 60;
        if (!durations.contains(initialDuration)) {
            durations.add(initialDuration);
            Collections.sort(durations);
        }
        List<String> durationLabels = new ArrayList<>();
        for (int value : durations) durationLabels.add(value + " minutes");
        int[] duration = {durations.indexOf(initialDuration)};
        DateTimeFormatter dateLabel = DateTimeFormatter.ofLocalizedDate(FormatStyle.MEDIUM);
        boolean clock24 = android.text.format.DateFormat.is24HourFormat(this);
        DateTimeFormatter timeLabel = DateTimeFormatter.ofPattern(clock24 ? "HH:mm" : "h:mm a", Locale.ENGLISH);
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(14), dp(18), dp(14));
        panel.setFocusableInTouchMode(true);
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, editing ? "Reschedule meeting" : "Schedule meeting", dialog);

        LinearLayout form = col();
        ScrollView fieldsView = boundedScroll(.63f);
        fieldsView.addView(form);
        panel.addView(fieldsView, lp(-1, -2));
        EditText name = meetingField(form, "Meeting title", "e.g. Weekly planning",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 180);
        if (editing) name.setText(meeting.optString("title"));
        formCaption(form, "Start date and time (IST)");
        TextView starts = txt("", 14, INK, false);
        TextView ends = txt("", 14, INK, false);
        Runnable updateWindow = () -> {
            LocalDateTime start = LocalDateTime.of(date[0], time[0]);
            LocalDateTime end = start.plusMinutes(durations.get(duration[0]));
            starts.setText("Starts · " + date[0].format(dateLabel) + ", " + time[0].format(timeLabel));
            String endDate = end.toLocalDate().equals(date[0]) ? "" : end.toLocalDate().format(dateLabel) + ", ";
            ends.setText("Ends · " + endDate + end.format(timeLabel));
        };
        Button pickDate = secondaryAction(date[0].format(dateLabel), () -> {});
        pickDate.setContentDescription("Meeting date, " + pickDate.getText());
        pickDate.setOnClickListener(view -> {
            hideKeyboard(name);
            DatePickerDialog picker = new DatePickerDialog(this, (ignored, year, month, day) -> {
                date[0] = LocalDate.of(year, month + 1, day);
                pickDate.setText(date[0].format(dateLabel));
                pickDate.setContentDescription("Meeting date, " + pickDate.getText());
                updateWindow.run();
            }, date[0].getYear(), date[0].getMonthValue() - 1, date[0].getDayOfMonth());
            picker.getDatePicker().setMinDate(LocalDate.now(INDIA_TIME).atStartOfDay(ZoneId.systemDefault()).toInstant().toEpochMilli());
            picker.setButton(DialogInterface.BUTTON_POSITIVE, "Set date", picker);
            picker.setButton(DialogInterface.BUTTON_NEGATIVE, "Cancel", (DialogInterface.OnClickListener) null);
            picker.show();
            picker.getButton(DialogInterface.BUTTON_POSITIVE).setTextColor(GREEN);
            picker.getButton(DialogInterface.BUTTON_NEGATIVE).setTextColor(FOREST);
        });
        Button pickTime = secondaryAction(time[0].format(timeLabel), () -> {});
        pickTime.setContentDescription("Meeting time, " + pickTime.getText());
        pickTime.setOnClickListener(view -> {
            hideKeyboard(name);
            editMeetingTime(time[0], clock24, value -> {
                time[0] = value;
                pickTime.setText(time[0].format(timeLabel));
                pickTime.setContentDescription("Meeting time, " + pickTime.getText());
                updateWindow.run();
            });
        });
        addActionGroup(form, pickDate, pickTime);
        TextView[] selectedDuration = new TextView[1];
        selectedDuration[0] = selector(form, "Duration", durationLabels.get(duration[0]), "calendar",
                () -> showChoices("Meeting duration", durationLabels, null, duration[0], index -> {
                    duration[0] = index;
                    selectedDuration[0].setText(durationLabels.get(index));
                    updateWindow.run();
                }));
        LinearLayout review = col();
        review.setBackground(outline(PALE));
        review.setPadding(dp(12), dp(9), dp(12), dp(9));
        review.addView(txt("Meeting window · IST", 13, FOREST, true));
        review.addView(starts);
        review.addView(ends);
        review.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        LinearLayout.LayoutParams reviewLayout = lp(-1, -2);
        reviewLayout.bottomMargin = dp(8);
        form.addView(review, reviewLayout);
        updateWindow.run();
        EditText agenda = meetingField(form, "Agenda (optional)", "What should the team prepare?",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE, 4000);
        EditText url = meetingField(form, "External link (optional)", "https://",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI, 500);
        if (editing) {
            agenda.setText(meeting.optString("agenda"));
            url.setText(meeting.optString("url"));
        }
        TextView error = txt("", 13, 0xff963b3d, true);
        error.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        panel.addView(error);
        error.setVisibility(View.GONE);
        String submitLabel = editing ? "Save schedule" : "Schedule meeting";
        Button schedule = action(submitLabel, () -> {});
        LinearLayout.LayoutParams submit = lp(-1, -2);
        submit.topMargin = dp(10);
        panel.addView(schedule, submit);
        schedule.setOnClickListener(view -> {
            String title = name.getText().toString().trim();
            if (title.isEmpty()) {
                name.setError("Enter a meeting title.");
                name.requestFocus();
                return;
            }
            LocalDateTime start = LocalDateTime.of(date[0], time[0]);
            if (start.isBefore(LocalDateTime.now(INDIA_TIME))) {
                error.setText("Choose a future start time in IST.");
                error.setVisibility(View.VISIBLE);
                return;
            }
            String link = url.getText().toString().trim();
            if (!link.isEmpty() && (!"https".equalsIgnoreCase(Uri.parse(link).getScheme()) || Uri.parse(link).getHost() == null)) {
                url.setError("Use an HTTPS meeting link.");
                url.requestFocus();
                return;
            }
            Map<String, String> request = fields(editing ? "meeting_reschedule" : "meeting");
            if (editing) {
                request.put("meeting", meeting.optString("id"));
                request.put("revision", meeting.optString("revision", "0"));
            }
            request.put("title", title);
            request.put("timezone", INDIA_TIME.getId());
            request.put("starts", start.format(DateTimeFormatter.ofPattern("uuuu-MM-dd'T'HH:mm", Locale.ROOT)));
            request.put("duration", durations.get(duration[0]).toString());
            request.put("agenda", agenda.getText().toString());
            request.put("url", link);
            schedule.setEnabled(false);
            schedule.setText(editing ? "Saving…" : "Scheduling…");
            error.setVisibility(View.GONE);
            hideKeyboard(name);
            post(request, () -> {
                dialog.dismiss();
                showPastMeetings = false;
                toast(editing ? "Meeting rescheduled." : "Meeting scheduled.");
                if (currentView.equals("meetings")) {
                    if (editing) meetingFocusId = meeting.optInt("id");
                    fetch("meetings", false);
                }
            }, message -> {
                schedule.setEnabled(true);
                schedule.setText(submitLabel);
                error.setText(message);
                error.setVisibility(View.VISIBLE);
            });
        });
        showWorkspaceDialog(dialog, Gravity.BOTTOM);
        dialog.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE);
        panel.requestFocus();
    }

    private void editMeetingTime(LocalTime current, boolean clock24, Consumer<LocalTime> confirmed) {
        LinearLayout panel = col();
        panel.setPadding(dp(18), dp(14), dp(18), dp(14));
        panel.setFocusableInTouchMode(true);
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel).create();
        dialogHeading(panel, "Meeting start time", dialog);
        LinearLayout form = col();
        ScrollView fields = boundedScroll(.48f);
        fields.addView(form);
        panel.addView(fields, lp(-1, -2));
        form.addView(txt(clock24 ? "India Standard Time · 24-hour clock" : "India Standard Time (IST)", 13, MUTED, false));
        LinearLayout clockFields = row();
        clockFields.setGravity(Gravity.TOP);
        form.addView(clockFields);
        LinearLayout hourPanel = col(), minutePanel = col();
        clockFields.addView(hourPanel, new LinearLayout.LayoutParams(0, -2, 1));
        LinearLayout.LayoutParams minuteLayout = new LinearLayout.LayoutParams(0, -2, 1);
        minuteLayout.setMarginStart(dp(10));
        clockFields.addView(minutePanel, minuteLayout);
        int displayHour = clock24 ? current.getHour() : (current.getHour() + 11) % 12 + 1;
        EditText hour = meetingField(hourPanel, clock24 ? "Hour (00–23)" : "Hour (1–12)", "HH", InputType.TYPE_CLASS_NUMBER, 2);
        EditText minute = meetingField(minutePanel, "Minute (00–59)", "MM", InputType.TYPE_CLASS_NUMBER, 2);
        hour.setText(String.format(Locale.ROOT, "%02d", displayHour));
        minute.setText(String.format(Locale.ROOT, "%02d", current.getMinute()));
        hour.setSelectAllOnFocus(true);
        minute.setSelectAllOnFocus(true);
        hour.setImeOptions(android.view.inputmethod.EditorInfo.IME_ACTION_NEXT);
        hour.setNextFocusForwardId(minute.getId());
        minute.setImeOptions(android.view.inputmethod.EditorInfo.IME_ACTION_DONE);
        boolean[] afternoon = {current.getHour() >= 12};
        if (!clock24) {
            Button am = secondaryAction("AM", () -> {});
            Button pm = secondaryAction("PM", () -> {});
            Runnable selectPeriod = () -> {
                styleFilter(am, !afternoon[0]);
                styleFilter(pm, afternoon[0]);
            };
            am.setOnClickListener(view -> { afternoon[0] = false; selectPeriod.run(); });
            pm.setOnClickListener(view -> { afternoon[0] = true; selectPeriod.run(); });
            addActionGroup(form, am, pm);
            selectPeriod.run();
        }
        Button setTime = action("Set time", () -> {
            int hourValue = meetingTimePart(hour, clock24 ? 0 : 1, clock24 ? 23 : 12);
            if (hourValue < 0) return;
            int minuteValue = meetingTimePart(minute, 0, 59);
            if (minuteValue < 0) return;
            int exactHour = clock24 ? hourValue : hourValue % 12 + (afternoon[0] ? 12 : 0);
            hideKeyboard(hour);
            confirmed.accept(LocalTime.of(exactHour, minuteValue));
            dialog.dismiss();
        });
        addActionGroup(panel, secondaryAction("Cancel", dialog::dismiss), setTime);
        minute.setOnEditorActionListener((view, actionId, event) -> {
            if (actionId != android.view.inputmethod.EditorInfo.IME_ACTION_DONE) return false;
            setTime.performClick();
            return true;
        });
        showWorkspaceDialog(dialog, Gravity.BOTTOM);
        dialog.getWindow().setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_RESIZE
                | WindowManager.LayoutParams.SOFT_INPUT_STATE_ALWAYS_HIDDEN);
        panel.requestFocus();
    }

    private int meetingTimePart(EditText field, int first, int last) {
        try {
            int value = Integer.parseInt(field.getText().toString());
            if (value >= first && value <= last) return value;
        } catch (NumberFormatException ignored) {
            // An empty input is invalid and never replaces the confirmed time.
        }
        field.requestFocus();
        field.setError("Enter a number from " + first + " to " + last + ".");
        return -1;
    }

    private EditText meetingField(LinearLayout form, String label, String hint, int type, int length) {
        TextView caption = txt(label, 13, INK, true);
        caption.setPadding(0, dp(6), 0, dp(4));
        EditText input = new EditText(this);
        input.setId(View.generateViewId());
        caption.setLabelFor(input.getId());
        input.setSingleLine((type & InputType.TYPE_TEXT_FLAG_MULTI_LINE) == 0);
        input.setInputType(type);
        input.setHint(hint);
        input.setFilters(new android.text.InputFilter[]{new android.text.InputFilter.LengthFilter(length)});
        input.setMinHeight(dp(48));
        input.setPadding(dp(12), dp(8), dp(12), dp(8));
        input.setBackground(outline(WHITE));
        applyTypography(input, 500);
        input.setTextSize(15);
        input.setTextColor(INK);
        input.setHintTextColor(MUTED);
        form.addView(caption);
        LinearLayout.LayoutParams layout = lp(-1, -2);
        layout.bottomMargin = dp(7);
        form.addView(input, layout);
        return input;
    }

    private void chooseRsvp(JSONObject meeting) {
        List<String> choices = Arrays.asList("Going", "Tentative", "Declined");
        showChoices("Meeting response", choices, null, choices.indexOf(meeting.optString("response")), index -> {
            Map<String,String> form = fields("rsvp");
            form.put("meeting", meeting.optString("id"));
            form.put("response", choices.get(index));
            post(form, () -> {
                toast("Response saved.");
                if ("meetings".equals(currentView)) {
                    meetingFocusId = meeting.optInt("id");
                    fetch("meetings", false);
                }
            }, this::toast);
        });
    }

    private void calendar(JSONObject meeting) {
        try {
            long start = LocalDateTime.parse(meeting.optString("starts").replace(' ', 'T')).toInstant(ZoneOffset.UTC).toEpochMilli();
            long end = start + meeting.optInt("duration_minutes", 60) * 60_000L;
            String description = (meeting.optString("agenda") + "\n" + meeting.optString("url")).trim();
            startActivity(new Intent(Intent.ACTION_INSERT, android.provider.CalendarContract.Events.CONTENT_URI)
                    .putExtra(android.provider.CalendarContract.Events.TITLE, meeting.optString("title"))
                    .putExtra(android.provider.CalendarContract.Events.DESCRIPTION, description)
                    .putExtra(android.provider.CalendarContract.EXTRA_EVENT_BEGIN_TIME, start)
                    .putExtra(android.provider.CalendarContract.EXTRA_EVENT_END_TIME, end));
        } catch (ActivityNotFoundException | DateTimeException error) {
            toast("Meeting time could not be added to the calendar.");
        }
    }
    private void team(JSONObject data) {
        JSONObject identity = data.optJSONObject("user");
        title("Workspace", "People", identity.optString("roleLabel", identity.optString("role")));
        if ("Admin".equals(identity.optString("role"))) {
            addAction("Manage people and roles", () -> openBusiness("/?p=team"));
        }
        JSONArray items = data.optJSONArray("items");
        for (int i = 0; items != null && i < items.length(); i++) {
            JSONObject person = items.optJSONObject(i);
            if (person == null) continue;
            LinearLayout profile = card();
            profile.addView(txt(person.optString("name"), 16, INK, true));
            profile.addView(txt(person.optString("roleLabel", person.optString("role")), 13, GREEN, true));
            profile.addView(txt(person.optString("email"), 13, MUTED, false));
        }
    }
    private void account(JSONObject data) {
        JSONObject person = data.optJSONObject("user");
        JSONObject licence = data.optJSONObject("license");
        title("Settings", "Account & license", person == null ? "" : person.optString("workspace"));
        LinearLayout profile = card();
        if (person != null) {
            profile.addView(txt(person.optString("name"), 19, INK, true));
            profile.addView(txt(person.optString("email") + " · " + person.optString("roleLabel", person.optString("role")), 13, MUTED, false));
            if (person.optBoolean("platform")) addActionGroup(profile, secondaryAction("Platform admin", () -> openBusiness("/?p=platform")));
        }
        LinearLayout plan = card();
        plan.addView(txt("Workspace plan", 18, INK, true));
        if (licence != null) {
            plan.addView(txt(licence.optString("plan") + " · Valid through " + licence.optString("expires"), 14, MUTED, false));
            String status = licence.optString("status");
            if (!status.isEmpty()) plan.addView(txt(status, 14, INK, true));
            plan.addView(txt("Seats in use: " + licence.optInt("used") + " / " + licence.optInt("seats"), 13, MUTED, false));
        }
        if (user().optBoolean("platform")) meetingAction(plan, "Manage workspace licenses", () -> openBusiness("/?p=platform"));

        LinearLayout releases = card();
        releases.addView(txt("Android releases", 18, INK, true));
        try {
            String version = getPackageManager().getPackageInfo(getPackageName(), 0).versionName;
            if (version != null) releases.addView(txt("Installed version " + version, 14, MUTED, false));
        } catch (PackageManager.NameNotFoundException ignored) {}
        releases.addView(txt(NativeAlerts.releaseNotificationsEnabled(this)
                ? "Release notifications are enabled on this device."
                : "Release notifications are blocked in Android settings.", 14, INK, false));
        releases.addView(txt(data.optBoolean("pushConfigured")
                ? "Firebase relay is configured."
                : "The server notification relay needs administrator attention.", 13, MUTED, false));
        meetingAction(releases, "Check for app update", () -> checkUpdate(true));
        meetingAction(releases, "Android release notification settings", this::openReleaseNotificationSettings);
        meetingAction(releases, "Notification preferences and delivery test", () -> openBusiness("/?p=notifications"));
        addAction("Employee profile", () -> openBusiness("/?p=employee_profile"));
        addAction("Privacy notice", () -> openBusiness("/?p=privacy"));
        addAction("Sign out", this::signOut);
    }

    private void openReleaseNotificationSettings() {
        try {
            startActivity(new Intent(android.provider.Settings.ACTION_CHANNEL_NOTIFICATION_SETTINGS)
                    .putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, getPackageName())
                    .putExtra(android.provider.Settings.EXTRA_CHANNEL_ID, NativeAlerts.releaseNotificationChannel()));
        } catch (ActivityNotFoundException error) {
            toast("Open Android Settings and select Azenta notifications.");
        }
    }
    private void signOut() {
        Map<String, String> request = fields("logout");
        request.put("token", getSharedPreferences("inbox", 0).getString("token", ""));
        post(request, () -> {
            getSharedPreferences("session", 0).edit().clear().apply();
            NativeAlerts.clearAccount(this);
            latestActivity = -1;
            unreadActivity = 0;
            inboxBadge.setVisibility(View.GONE);
            currentData = null;
            open("home");
        });
    }
    private void checkUpdate(boolean manual) {
        if (getPackageName().endsWith(".debug")) {
            if (manual) toast("Application updates are available in the production build.");
            return;
        }
        io.execute(() -> {
            try {
                JSONObject release = AppUpdate.release();
                runOnUiThread(() -> showUpdate(release, manual));
            } catch (Exception error) {
                if (manual) runOnUiThread(() -> toast("Could not check for updates."));
            }
        });
    }

    private void showUpdate(JSONObject release, boolean manual) {
        if (isFinishing() || isDestroyed() || updateDownloading || (updateDialog != null && updateDialog.isShowing())) return;
        String delivery = release.optString("delivery");
        if ("paused".equals(delivery)) {
            if (manual) toast("Android updates are temporarily paused.");
            return;
        }
        if (!"direct".equals(delivery) && !"review".equals(delivery)) {
            if (manual) toast("No Android download is currently published.");
            return;
        }
        int version = release.optInt("versionCode");
        if (version <= AppUpdate.installedVersion(this)) {
            if (manual) toast("Azenta is up to date.");
            return;
        }
        if (!manual && version <= getPreferences(0).getInt("offered_version", 0)) return;
        getPreferences(0).edit().putInt("offered_version", version).apply();
        if ("review".equals(delivery)) {
            updateDialog = new AlertDialog.Builder(this)
                    .setTitle("Azenta update available")
                    .setMessage("Version " + release.optString("versionName") + " is available on the Azenta website.")
                    .setNegativeButton("Later", null)
                    .setPositiveButton("View release", (dialog, button) -> openReleaseWebsite())
                    .show();
            return;
        }
        String hash = release.optString("sha256");
        String versionName = release.optString("versionName");
        long total = release.optLong("bytes", -1);
        long saved = AppUpdate.partialBytes(this, version, hash);
        String message = "Version " + versionName + " is available.";
        if (saved > 0) message += "\n\n" + updateSize(saved, total) + " saved. Resume from there.";
        else if (total > 0) message += "\n\nDownload size " + updateSize(total, -1) + ".";
        updateDialog = new AlertDialog.Builder(this)
                .setTitle("Update Azenta")
                .setMessage(message)
                .setNegativeButton("Later", null)
                .setPositiveButton(saved > 0 ? "Resume download" : "Download", (dialog, button) -> fetchUpdate(version, hash, versionName, total))
                .show();
    }

    private void openReleaseWebsite() {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(NativeAlerts.ORIGIN + "/?p=app_update")));
        } catch (ActivityNotFoundException unavailable) {
            toast("Open azenta.ashki.in in your browser to view the release.");
        }
    }

    private String updateSize(long current, long total) {
        String size = android.text.format.Formatter.formatFileSize(this, current);
        return total > 0 ? size + " of " + android.text.format.Formatter.formatFileSize(this, total) : size;
    }

    private void fetchUpdate(int version, String hash, String versionName, long total) {
        updateDownloading = true;
        long saved = AppUpdate.partialBytes(this, version, hash);
        LinearLayout panel = col();
        panel.setPadding(dp(22), dp(20), dp(22), dp(18));
        panel.setBackgroundColor(CANVAS);
        panel.addView(txt("Azenta " + versionName, 15, GREEN, true));
        TextView stage = txt("", 23, INK, true);
        ViewCompat.setAccessibilityHeading(stage, true);
        panel.addView(stage);
        TextView percent = txt("", 31, GREEN, true);
        percent.setPadding(0, dp(8), 0, dp(5));
        panel.addView(percent);
        ProgressBar progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setMax(100);
        progress.setIndeterminate(true);
        progress.setProgressTintList(android.content.res.ColorStateList.valueOf(GREEN));
        progress.setProgressBackgroundTintList(android.content.res.ColorStateList.valueOf(LINE));
        progress.setIndeterminateTintList(android.content.res.ColorStateList.valueOf(GREEN));
        panel.addView(progress, lp(-1, 12));
        TextView amount = txt("", 14, INK, true);
        amount.setPadding(0, dp(9), 0, 0);
        panel.addView(amount);
        TextView detail = txt("", 13, MUTED, false);
        detail.setPadding(0, dp(9), 0, 0);
        panel.addView(detail);
        Consumer<AppUpdate.Progress> render = transfer -> {
            boolean resumed = transfer.resumedFrom() > 0;
            switch (transfer.stage()) {
                case CONNECTING -> {
                    stage.setText(resumed ? "Resuming download" : "Connecting");
                    detail.setText(resumed ? "Continuing from saved progress." : "Connecting to the Azenta server.");
                }
                case TRANSFERRING -> {
                    stage.setText(resumed ? "Resuming download" : "Downloading update");
                    detail.setText(resumed ? "Resumed from " + updateSize(transfer.resumedFrom(), -1) + "."
                            : "Progress is saved as the file downloads.");
                }
                case RECONNECTING -> {
                    stage.setText("Reconnecting");
                    detail.setText(resumed ? "Saved " + updateSize(transfer.bytes(), -1) + ". Retrying automatically."
                            : "Trying the download again.");
                }
                case VERIFYING -> {
                    stage.setText("Verifying update");
                    detail.setText("Checking the download and its signing certificate.");
                }
            }
            int value = transfer.percent();
            progress.setIndeterminate(value < 0);
            percent.setVisibility(value < 0 ? View.GONE : View.VISIBLE);
            if (value >= 0) {
                progress.setProgress(value);
                percent.setText(String.format(Locale.getDefault(), "%d%%", value));
            }
            amount.setText(updateSize(transfer.bytes(), transfer.total()) + " downloaded");
        };
        render.accept(new AppUpdate.Progress(AppUpdate.Stage.CONNECTING, saved, total, saved));
        AlertDialog dialog = new AlertDialog.Builder(this).setView(panel)
                .setCancelable(false).create();
        dialog.show();
        io.execute(() -> {
            try {
                Intent installer = AppUpdate.download(getApplicationContext(), version, hash, total, transfer -> runOnUiThread(() -> {
                    if (!isDestroyed()) render.accept(transfer);
                }));
                runOnUiThread(() -> {
                    if (isFinishing() || isDestroyed()) return;
                    updateDownloading = false;
                    dialog.dismiss();
                    installUpdate(installer);
                });
            } catch (Exception error) {
                runOnUiThread(() -> {
                    if (isDestroyed()) return;
                    updateDownloading = false;
                    dialog.dismiss();
                    long remaining = AppUpdate.partialBytes(this, version, hash);
                    updateDialog = new AlertDialog.Builder(this)
                            .setTitle("Update paused")
                            .setMessage(remaining > 0 ? updateSize(remaining, total) + " saved. Resume from there when the connection is stable."
                                    : "Azenta could not download or verify this update. Retry to start a fresh download.")
                            .setNegativeButton("Later", null)
                            .setPositiveButton(remaining > 0 ? "Resume download" : "Retry", (choice, button) -> fetchUpdate(version, hash, versionName, total))
                            .show();
                });
            }
        });
    }

    private void installUpdate(Intent installer) {
        try {
            if (getPackageManager().canRequestPackageInstalls()) {
                pendingInstaller = null;
                startActivity(installer);
                return;
            }
            pendingInstaller = installer;
            new AlertDialog.Builder(this).setTitle("Allow Azenta updates")
                    .setMessage("Android asks you to allow installation from Azenta before opening its package installer.")
                    .setNegativeButton("Later", (dialog, which) -> pendingInstaller = null)
                    .setPositiveButton("Open Android settings", (dialog, which) -> {
                        try {
                            startActivityForResult(new Intent(android.provider.Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,
                                    Uri.parse("package:" + getPackageName())), ALLOW_INSTALL);
                        } catch (ActivityNotFoundException error) {
                            pendingInstaller = null;
                            toast("Android installation settings are unavailable.");
                        }
                    }).show();
        } catch (ActivityNotFoundException | SecurityException error) {
            toast("Android could not open the package installer.");
        }
    }

    private void download(String path,String name){DownloadManager.Request req=new DownloadManager.Request(Uri.parse(NativeAlerts.ORIGIN+path));String ck=cookie();if(ck!=null)req.addRequestHeader("Cookie",ck);req.setTitle(name).setDescription("Downloading from your Azenta workspace").setDestinationInExternalFilesDir(this,Environment.DIRECTORY_DOWNLOADS,UUID.randomUUID()+"-"+name.replaceAll("[^A-Za-z0-9._ -]","_"));req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);((DownloadManager)getSystemService(DOWNLOAD_SERVICE)).enqueue(req);}
    private void hideKeyboard(View v){((InputMethodManager)getSystemService(INPUT_METHOD_SERVICE)).hideSoftInputFromWindow(v.getWindowToken(),0);}
    private void toast(String text){Toast.makeText(this,text,Toast.LENGTH_SHORT).show();}
    private final NativeAlerts.Listener activityListener = (latest, unread) -> runOnUiThread(() -> {
        if (!resumed || currentData == null || !currentData.has("user")) return;
        boolean incoming = latestActivity >= 0 && latest != latestActivity;
        boolean countChanged = unread >= 0 && unread != unreadActivity;
        latestActivity = latest;
        if (unread >= 0) {
            unreadActivity = unread;
            inboxBadge.setVisibility(unread > 0 ? View.VISIBLE : View.GONE);
            inboxBadge.setText(unread > 99 ? "99+" : Integer.toString(unread));
            toolbarInbox.setContentDescription(unread > 0 ? "Open inbox, " + unread + " unread" : "Open inbox");
        }
        if (navigating) return;
        if (incoming && currentView.equals("chat")) fetchChatPage(false);
        if ((incoming || countChanged) && currentView.equals("inbox") && currentData.has("unread")
                && currentData.optInt("unread") != unread) fetch("inbox", false);
    });
    @Override protected void onResume(){
        super.onResume();
        resumed=true;
        NativeAlerts.listener = activityListener;
        long now = System.currentTimeMillis();
        if (now - getPreferences(0).getLong("last_update_check", 0) >= 3600000L) {
            getPreferences(0).edit().putLong("last_update_check", now).apply();
            checkUpdate(false);
        }
        pollInbox();
        if(currentView.equals("chat"))fetchChatPage(false);
    }
    private void pollInbox(){
        if (!resumed) return;
        if (currentData != null && currentData.has("user")) NativeAlerts.refreshAsync(this);
        handler.removeCallbacks(pollInboxTask);
        handler.postDelayed(pollInboxTask,5000);
    }
    private final Runnable pollInboxTask=this::pollInbox;
    @Override protected void onPause(){
        resumed=false;
        if (NativeAlerts.listener == activityListener) NativeAlerts.listener = null;
        handler.removeCallbacksAndMessages(null);
        super.onPause();
    }
    @Override public void onBackPressed() {
        if (navigating && currentData != null) {
            requestId++;
            if (pageRequest != null) pageRequest.cancel(false);
            navigating = false;
            navigationProgress.setVisibility(View.INVISIBLE);
            scheduleChatPoll();
            return;
        }
        if (currentData == null || !currentData.has("user")) {
            if ("login".equals(authMode)) super.onBackPressed();
            else {
                authMode = "login";
                showLogin(false);
            }
            return;
        }
        switch (currentView) {
            case "task_discussion" -> open(discussionReturnView == null ? "tasks" : discussionReturnView);
            case "objective" -> open("objectives");
            case "home" -> super.onBackPressed();
            default -> open("home");
        }
    }
    @Override protected void onDestroy(){handler.removeCallbacksAndMessages(null);io.shutdownNow();lookup.shutdownNow();super.onDestroy();}
}
