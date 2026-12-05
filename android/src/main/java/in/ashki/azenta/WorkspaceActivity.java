package in.ashki.azenta;

import android.app.*;
import android.os.*;
import android.content.*;
import android.net.Uri;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.text.InputType;
import android.view.*;
import android.widget.*;
import org.jsoup.Jsoup;
import org.jsoup.nodes.*;
import org.json.*;
import java.time.LocalDate;
import java.net.*;
import java.io.*;
import java.util.*;
import java.util.concurrent.*;
import java.nio.charset.StandardCharsets;

public final class WorkspaceActivity extends Activity {
    private static final int INK=0xff172c28, MUTED=0xff60736d, GREEN=0xff14645c, FOREST=0xff153833, PAPER=0xffffffff, CANVAS=0xfff3f7f5;
    private final ExecutorService io=Executors.newSingleThreadExecutor();
    private final ArrayDeque<String> history=new ArrayDeque<>();
    private final Handler timer=new Handler(Looper.getMainLooper());
    private String path="/";
    private LinearLayout page,root;
    private ScrollView scroll;
    private Button menu;
    private LinearLayout tabs;
    private Element navigation;
    private int generation;
    private Typeface manrope;
    private boolean resumed;
    private final Runnable notificationRefresh=new Runnable(){public void run(){if(resumed&&!isFinishing()&&!isDestroyed()){NativeAlerts.refreshAsync(WorkspaceActivity.this);timer.postDelayed(this,45_000);}}};
    private final Runnable chatRefresh=new Runnable(){public void run(){if(!resumed||isFinishing()||isDestroyed()||!path.contains("p=chat")||path.contains("before="))return;if(hasWindowFocus()&&!(getCurrentFocus() instanceof EditText))load(path,null,null,false);else timer.postDelayed(this,2_000);}};
    private interface Value { String get(); }
    private Button picker;
    private final Map<Button,Uri> attachments=new HashMap<>();

    @Override public void onCreate(Bundle state){
        super.onCreate(state);
        try{manrope=getResources().getFont(R.font.manrope);}catch(RuntimeException ignored){manrope=Typeface.create("sans-serif",Typeface.NORMAL);}
        root=column(); root.setBackgroundColor(CANVAS);
        root.setOnApplyWindowInsetsListener((v,i)->{v.setPadding(i.getSystemWindowInsetLeft(),i.getSystemWindowInsetTop(),i.getSystemWindowInsetRight(),i.getSystemWindowInsetBottom());return i;});
        LinearLayout bar=new LinearLayout(this); bar.setGravity(Gravity.CENTER_VERTICAL);bar.setPadding(dp(12),0,dp(8),0);bar.setBackgroundColor(FOREST);root.addView(bar,new LinearLayout.LayoutParams(-1,dp(58)));
        menu=button(bar,"Azenta  ▾",()->openMenu());
        Button tasks=button(bar,"My tasks",()->load("/?p=mobile_tasks",null,null,true));
        tasks.setVisibility(View.GONE);tasks.setTag("planner");
        Button refresh=button(bar,"↻",()->load(path,null,null,false));refresh.setContentDescription("Refresh");refresh.setMinWidth(dp(48));
        scroll=new ScrollView(this);scroll.setClipToPadding(false);root.addView(scroll,new LinearLayout.LayoutParams(-1,0,1));page=column();page.setPadding(dp(20),dp(18),dp(20),dp(30));scroll.addView(page);
        tabs=new LinearLayout(this);tabs.setPadding(dp(4),dp(5),dp(4),dp(5));tabs.setBackgroundColor(FOREST);tabs.setVisibility(View.GONE);root.addView(tabs);
        setContentView(root);
        try{NativeAlerts.schedule(this);}catch(RuntimeException e){android.util.Log.w("Azenta","Notifications unavailable",e);}
        if(Build.VERSION.SDK_INT>=33&&!getPreferences(0).getBoolean("asked",false)){
            getPreferences(0).edit().putBoolean("asked",true).apply();requestPermissions(new String[]{"android.permission.POST_NOTIFICATIONS"},9);
        }
        String dest=getIntent().getStringExtra("destination");
        load(state!=null?state.getString("page","/"):dest!=null&&dest.startsWith("/?p=")?dest:"/",null,null,false);
    }
    private int dp(int n){return Math.round(n*getResources().getDisplayMetrics().density);}
    private LinearLayout column(){LinearLayout l=new LinearLayout(this);l.setOrientation(1);return l;}
    private void updateTabs(){
        tabs.removeAllViews();
        tabs.setVisibility(navigation==null?View.GONE:View.VISIBLE);
        if(navigation==null)return;
        String[] names={"Home","Targets","My tasks","Chat","Activity"};
        String[] routes={"home","objectives","mobile_tasks","chat","activity"};
        Uri current=Uri.parse(path);
        String route=current.getQueryParameter("p");
        if(route==null)route="home";
        if(route.equals("objective"))route="objectives";
        for(int i=0;i<routes.length;i++){
            String destination=routes[i];
            Button tab=button(tabs,names[i],()->load("/?p="+destination,null,null,true));
            tab.setLayoutParams(new LinearLayout.LayoutParams(0,dp(56),1));
            tab.setPadding(dp(1),0,dp(1),0);tab.setTextSize(10);tab.setMinWidth(0);
            tab.setSelected(destination.equals(route));
            tab.setBackgroundColor(tab.isSelected()?GREEN:FOREST);
        }
    }
    private Button button(LinearLayout l,String title,Runnable action){
        Button b=new Button(this);b.setText(title);b.setAllCaps(false);b.setTextColor(Color.WHITE);b.setTextSize(14);b.setTypeface(Typeface.create(manrope,Typeface.BOLD));b.setMinHeight(dp(46));b.setPadding(dp(14),0,dp(14),0);b.setBackground(tint(GREEN,dp(2)));
        LinearLayout.LayoutParams params=new LinearLayout.LayoutParams(-2,-2);params.setMargins(0,dp(4),dp(6),dp(4));l.addView(b,params);b.setOnClickListener(v->action.run());return b;
    }
    private GradientDrawable tint(int color,int radius){GradientDrawable d=new GradientDrawable();d.setColor(color);d.setCornerRadius(radius);return d;}
    private void label(LinearLayout l,String text,int size){
        if(text.isEmpty())return;TextView t=new TextView(this);t.setText(text);t.setTextSize(size);t.setTextColor(INK);t.setTypeface(manrope);t.setTextIsSelectable(true);t.setPadding(0,dp(5),0,dp(5));t.setLineSpacing(dp(2),1f);l.addView(t);
    }
    private void openMenu(){
        if(navigation==null)return;PopupMenu popup=new PopupMenu(this,menu);
        for(Element a:navigation.select("a[href]"))popup.getMenu().add(a.text()).setOnMenuItemClickListener(i->{link(a);return true;});
        popup.getMenu().add("Check for updates").setOnMenuItemClickListener(i->{checkUpdate();return true;});
        popup.getMenu().add("Share workspace link").setOnMenuItemClickListener(i->{
            Intent send=new Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT,NativeAlerts.ORIGIN+path);
            startActivity(Intent.createChooser(send,"Share workspace link"));return true;
        });
        popup.show();
    }
    private void checkUpdate(){
        io.execute(()->{
            try{
                HttpURLConnection connection=NativeAlerts.open("/android/release.json",null);
                JSONObject release;
                try{release=new JSONObject(NativeAlerts.read(connection.getInputStream()));}
                finally{connection.disconnect();}
                int installed=getPackageManager().getPackageInfo(getPackageName(),0).versionCode;
                int latest=release.getInt("versionCode");
                runOnUiThread(()->{
                    if(isFinishing()||isDestroyed())return;
                    if(latest<=installed){Toast.makeText(this,"Azenta is up to date",Toast.LENGTH_SHORT).show();return;}
                    new AlertDialog.Builder(this).setTitle("Azenta update available")
                        .setMessage("Version "+release.optString("versionName")+" is ready to download.")
                        .setNegativeButton("Later",null).setPositiveButton("Open download",(d,w)->{
                            try{startActivity(new Intent(Intent.ACTION_VIEW,Uri.parse(NativeAlerts.ORIGIN+"/android/azenta-"+latest+".apk")));}
                            catch(ActivityNotFoundException e){Toast.makeText(this,"No browser available",Toast.LENGTH_SHORT).show();}
                        }).show();
                });
            }catch(Exception error){runOnUiThread(()->Toast.makeText(this,"Unable to check for updates",Toast.LENGTH_SHORT).show());}
        });
    }
    private void link(Element a){
        String href=a.attr("href");
        if(href.startsWith("/?p=file")){download(href,a.text());return;}
        if(href.startsWith("/")&&!href.startsWith("//"))load(href,null,null,true);
        else if(href.startsWith("https://"))startActivity(new Intent(Intent.ACTION_VIEW,Uri.parse(href)));
    }
    private void download(String href,String name){
        DownloadManager.Request req=new DownloadManager.Request(Uri.parse(NativeAlerts.ORIGIN+href));
        String c=cookie();if(c!=null)req.addRequestHeader("Cookie",c);
        req.setTitle(name).setDestinationInExternalFilesDir(this,Environment.DIRECTORY_DOWNLOADS,UUID.randomUUID()+"-"+name.replaceAll("[^a-zA-Z0-9._ -]","_")).setNotificationVisibility(1);
        ((DownloadManager)getSystemService(DOWNLOAD_SERVICE)).enqueue(req);
    }
    private String cookie(){return getSharedPreferences("session",0).getString("cookie",null);}
    private void load(String target,Map<String,String> fields,Uri attachment,boolean remember){
        if(!target.startsWith("/")||target.startsWith("//"))return;
        int ticket=++generation; String previous=path;
        page.setEnabled(false);menu.setEnabled(false);
        io.execute(()->{
            try{
                String location=target;Document doc=null;
                for(int hop=0;hop<4;hop++){
                    HttpURLConnection conn=NativeAlerts.open(location,cookie());
                    try{
                        if(hop==0&&fields!=null)send(conn,fields,attachment);
                        int status=conn.getResponseCode();
                        if(location.equals("/?p=mobile_tasks")&&status==200){
                            JSONObject planner=new JSONObject(NativeAlerts.read(conn.getInputStream()));
                            runOnUiThread(()->{if(ticket==generation&&!isDestroyed()){
                                if(remember&&!previous.equals(target))history.push(previous);
                                path=target;page.setEnabled(true);menu.setEnabled(true);updateTabs();showPlanner(planner);
                            }});
                            return;
                        }
                        if(location.equals("/?p=mobile_tasks")&&status==401){location="/";continue;}
                        for(Map.Entry<String,List<String>> header:conn.getHeaderFields().entrySet())
                            if("Set-Cookie".equalsIgnoreCase(header.getKey()))for(String val:header.getValue())
                                if(val.startsWith("azenta="))getSharedPreferences("session",0).edit().putString("cookie",val.split(";",2)[0]).apply();
                        if(status==303||status==302){location=conn.getHeaderField("Location");if(location==null||!location.startsWith("/")||location.startsWith("//"))throw new IOException();continue;}
                        try(InputStream in=status>=400?conn.getErrorStream():conn.getInputStream()){doc=Jsoup.parse(in,"UTF-8",NativeAlerts.ORIGIN);}
                        break;
                    }finally{conn.disconnect();}
                }
                if(doc==null)throw new IOException();
                Document model=doc;String finalPath=location;
                runOnUiThread(()->{if(ticket!=generation||isDestroyed())return;
                    if(remember&&!previous.equals(finalPath))history.push(previous);path=finalPath;
                    page.removeAllViews();attachments.clear();navigation=model.selectFirst("aside nav");
                    updateTabs();
                    root.findViewWithTag("planner").setVisibility(navigation==null?View.GONE:View.VISIBLE);
                    menu.setEnabled(navigation!=null);page.setEnabled(true);
                    Element main=model.selectFirst("main.content,section.entry,main.errorpage");
                    if(main!=null)render(main,page);else label(page,"Workspace unavailable",20);
                    scroll.scrollTo(0,0);NativeAlerts.refreshAsync(this);startChatRefresh();
                });
            }catch(Exception e){runOnUiThread(()->{if(ticket==generation&&!isDestroyed()){page.setEnabled(true);menu.setEnabled(navigation!=null);label(page,"Connection failed. Tap Refresh to retry.",16);}});}
        });
    }
    private void showPlanner(JSONObject data){
        timer.removeCallbacksAndMessages(null);page.removeAllViews();
        label(page,"My tasks",28);
        EditText search=new EditText(this);search.setSingleLine();search.setHint("Search tasks or objectives");page.addView(search);
        Spinner filter=new Spinner(this);
        String[] filters={"Open tasks","Due today","Past deadline","Next seven days","Blocked","Completed","All tasks"};
        filter.setAdapter(new ArrayAdapter<>(this,android.R.layout.simple_spinner_dropdown_item,filters));page.addView(filter);
        LinearLayout cards=column();page.addView(cards);
        Runnable draw=()->{
            cards.removeAllViews();
            JSONArray tasks=data.optJSONArray("tasks");LocalDate today=LocalDate.parse(data.optString("today"));
            String term=search.getText().toString().trim().toLowerCase(Locale.ROOT);
            for(int i=0;i<tasks.length();i++){
                JSONObject task=tasks.optJSONObject(i);
                String title=task.optString("title"),objective=task.optString("objective_title"),status=task.optString("status");
                if(!(title+" "+objective).toLowerCase(Locale.ROOT).contains(term))continue;
                LocalDate due=LocalDate.parse(task.optString("due"));boolean done=status.equals("Done");
                int choice=filter.getSelectedItemPosition();
                if(choice<5&&done||choice==5&&!done||choice==1&&!due.equals(today)||choice==2&&!due.isBefore(today)
                    ||choice==3&&(due.isBefore(today)||due.isAfter(today.plusDays(6)))||choice==4&&!status.equals("Blocked"))continue;
                LinearLayout card=column();cards.addView(card);label(card,title,20);label(card,objective+" · "+due+" · "+status,15);
                button(card,"Open objective",()->load("/?p=objective&id="+task.optInt("objective"),null,null,true));
                button(card,"Change status",()->{
                    String[] states={"Planned","In progress","Blocked","Done"};
                    new AlertDialog.Builder(this).setTitle(title).setItems(states,(d,n)->{
                        Map<String,String> fields=new HashMap<>();fields.put("action","status");fields.put("csrf",data.optString("csrf"));
                        fields.put("objective",task.optString("objective"));fields.put("task",task.optString("id"));fields.put("status",states[n]);
                        load("/?p=objective&id="+task.optInt("objective"),fields,null,true);
                    }).show();
                });
                button(card,"Add deadline to calendar",()->{
                    long start=due.atStartOfDay(java.time.ZoneOffset.UTC).toInstant().toEpochMilli();
                    Intent calendar=new Intent(Intent.ACTION_INSERT,android.provider.CalendarContract.Events.CONTENT_URI)
                        .putExtra("title",title).putExtra("description",objective).putExtra("allDay",true)
                        .putExtra("beginTime",start).putExtra("endTime",start+86400000L);
                    try{startActivity(calendar);}catch(ActivityNotFoundException e){Toast.makeText(this,"No calendar app available",Toast.LENGTH_SHORT).show();}
                });
            }
            if(cards.getChildCount()==0)label(cards,"No matching tasks",16);
        };
        filter.setOnItemSelectedListener(new AdapterView.OnItemSelectedListener(){
            public void onItemSelected(AdapterView<?> parent,View v,int pos,long id){draw.run();}
            public void onNothingSelected(AdapterView<?> parent){}
        });
        search.addTextChangedListener(new android.text.TextWatcher(){
            public void afterTextChanged(android.text.Editable text){draw.run();}
            public void beforeTextChanged(CharSequence s,int start,int count,int after){}
            public void onTextChanged(CharSequence s,int start,int before,int count){}
        });
        draw.run();scroll.scrollTo(0,0);
    }
    private void send(HttpURLConnection conn,Map<String,String> fields,Uri file)throws IOException{
        conn.setRequestMethod("POST");conn.setDoOutput(true);
        String boundary="Azenta"+UUID.randomUUID();
        conn.setRequestProperty("Content-Type","multipart/form-data; boundary="+boundary);
        try(DataOutputStream out=new DataOutputStream(conn.getOutputStream())){
            for(Map.Entry<String,String> f:fields.entrySet()){out.writeBytes("--"+boundary+"\r\nContent-Disposition: form-data; name=\""+f.getKey()+"\"\r\n\r\n");out.write(f.getValue().getBytes(StandardCharsets.UTF_8));out.writeBytes("\r\n");}
            if(file!=null){
                String name="document";try(android.database.Cursor c=getContentResolver().query(file,new String[]{"_display_name"},null,null,null)){if(c!=null&&c.moveToFirst())name=c.getString(0);}
                out.writeBytes("--"+boundary+"\r\nContent-Disposition: form-data; name=\"file\"; filename=\""+name.replaceAll("[^A-Za-z0-9._ -]","_")+"\"\r\nContent-Type: application/octet-stream\r\n\r\n");
                try(InputStream in=getContentResolver().openInputStream(file)){byte[] buf=new byte[8192];int n,total=0;while((n=in.read(buf))!=-1){total+=n;if(total>8388608)throw new IOException("File too large");out.write(buf,0,n);}}
                out.writeBytes("\r\n");
            }
            out.writeBytes("--"+boundary+"--\r\n");
        }
    }
    private void render(Element e,LinearLayout l){
        if(e.hasClass("app-download"))return;
        if(e.hasClass("authlinks")){HorizontalScrollView rail=new HorizontalScrollView(this);rail.setHorizontalScrollBarEnabled(false);LinearLayout links=new LinearLayout(this);links.setGravity(Gravity.CENTER_VERTICAL);for(Element a:e.select("a[href]")){TextView link=new TextView(this);link.setText(a.text());link.setTextColor(GREEN);link.setTextSize(13);link.setTypeface(Typeface.create(manrope,Typeface.BOLD));link.setPadding(dp(10),dp(12),dp(10),dp(12));link.setOnClickListener(v->this.link(a));links.addView(link);}rail.addView(links);l.addView(rail);return;}
        if(e.hasClass("metrics")){renderMetrics(e,l);return;}
        if(e.hasClass("goalrow")){renderGoal(e,l);return;}
        if(e.hasClass("empty")){renderEmpty(e,l);return;}
        if(e.hasClass("tag")){TextView chip=new TextView(this);chip.setText(e.text());chip.setTextColor(GREEN);chip.setTextSize(12);chip.setTypeface(Typeface.create(manrope,Typeface.BOLD));chip.setPadding(dp(9),dp(4),dp(9),dp(4));chip.setBackground(tint(0xffe2f0e9,dp(16)));l.addView(chip);return;}
        if(e.hasClass("panel")||e.tagName().equals("article")){
            LinearLayout card=column();card.setBackground(tint(PAPER,dp(5)));
            card.setPadding(dp(17),dp(14),dp(17),dp(14));
            LinearLayout.LayoutParams layout=new LinearLayout.LayoutParams(-1,-2);
            layout.bottomMargin=dp(12);l.addView(card,layout);
            for(Element child:e.children())render(child,card);
            return;
        }
        if(e.hasClass("intro")){for(Element child:e.children())render(child,l);return;}
        switch(e.tagName()){
            case "form": form(e,l);return;
            case "a": button(l,e.text(),()->link(e));return;
            case "details":
                LinearLayout inside=column();button(l,e.selectFirst("summary").text()+"  ▾",()->inside.setVisibility(inside.getVisibility()==View.GONE?View.VISIBLE:View.GONE));
                l.addView(inside);inside.setVisibility(View.GONE);
                for(Element child:e.children())if(!child.tagName().equals("summary"))render(child,inside);return;
            case "h1":heading(l,e.text(),30,true);return;
            case "h2":heading(l,e.text(),21,true);return;
            case "h3":heading(l,e.text(),16,false);return;
            case "small": {TextView t=new TextView(this);t.setText(e.text());t.setTextSize(12);t.setTextColor(MUTED);t.setPadding(0,dp(2),0,dp(5));l.addView(t);return;}
            case "strong": {TextView t=new TextView(this);t.setText(e.text());t.setTextSize(15);t.setTextColor(INK);t.setTypeface(Typeface.create(manrope,Typeface.BOLD));l.addView(t);return;}
            case "progress":ProgressBar progress=new ProgressBar(this,null,android.R.attr.progressBarStyleHorizontal);progress.setMax(Integer.parseInt(e.attr("max")));progress.setProgress(Integer.parseInt(e.attr("value")));l.addView(progress);return;
            case "tr":label(l,String.join("   ",e.children().eachText()),15);return;
            case "script":case "img":return;
            default:for(Node node:e.childNodes()){if(node instanceof TextNode)label(l,((TextNode)node).text().trim(),16);else if(node instanceof Element)render((Element)node,l);}
        }
    }
    private void heading(LinearLayout l,String text,int size,boolean bold){TextView t=new TextView(this);t.setText(text);t.setTextSize(size);t.setTextColor(INK);t.setTypeface(Typeface.create(manrope,bold?Typeface.BOLD:Typeface.NORMAL));t.setPadding(0,dp(5),0,dp(7));t.setLetterSpacing(-.02f);l.addView(t);}
    private void renderEmpty(Element e,LinearLayout l){LinearLayout box=column();box.setPadding(dp(13),dp(10),dp(13),dp(10));box.setBackground(tint(0xffedf5f1,dp(3)));TextView text=new TextView(this);text.setText(e.text());text.setTextSize(14);text.setTextColor(MUTED);text.setTypeface(manrope);text.setLineSpacing(dp(3),1f);box.addView(text);l.addView(box,new LinearLayout.LayoutParams(-1,-2));}
    private void renderMetrics(Element e,LinearLayout l){LinearLayout row=new LinearLayout(this);row.setOrientation(0);row.setWeightSum(3);LinearLayout.LayoutParams rp=new LinearLayout.LayoutParams(-1,-2);rp.bottomMargin=dp(12);l.addView(row,rp);int index=0;for(Element item:e.children()){LinearLayout card=column();card.setPadding(dp(11),dp(12),dp(7),dp(11));card.setBackground(tint(index==0?FOREST:index==1?0xffe5ece8:0xffdcebe3,dp(4)));LinearLayout.LayoutParams cp=new LinearLayout.LayoutParams(0,dp(88),1);cp.setMargins(index==0?0:dp(6),0,0,0);row.addView(card,cp);for(Element child:item.children()){if(child.tagName().equals("b")){TextView n=new TextView(this);n.setText(child.text());n.setTextSize(25);n.setTextColor(index==0?Color.WHITE:INK);n.setTypeface(Typeface.create(manrope,Typeface.BOLD));card.addView(n);}else{TextView label=new TextView(this);label.setText(child.text());label.setTextSize(11);label.setTextColor(index==0?0xffd4e4de:MUTED);label.setTypeface(manrope);card.addView(label);}}index++;}}
    private void renderGoal(Element e,LinearLayout l){LinearLayout card=column();card.setPadding(dp(14),dp(11),dp(14),dp(11));card.setBackground(tint(PAPER,dp(4)));LinearLayout.LayoutParams p=new LinearLayout.LayoutParams(-1,-2);p.bottomMargin=dp(8);l.addView(card,p);for(Element child:e.children())render(child,card);}
    private void form(Element f,LinearLayout l){
        Map<String,Value> values=new LinkedHashMap<>();Button[] file={null};
        for(Element e:f.select("input,textarea,select")){
            String name=e.attr("name"),type=e.attr("type");
            if(type.equals("hidden")){values.put(name,()->e.attr("value"));continue;}
            String title=e.parent().ownText();label(l,title,15);
            if(type.equals("file")){file[0]=button(l,"Choose file",()->{picker=file[0];startActivityForResult(new Intent(Intent.ACTION_OPEN_DOCUMENT).setType("*/*").addCategory(Intent.CATEGORY_OPENABLE),14);});continue;}
            if(e.tagName().equals("select")){
                Spinner spin=new Spinner(this);List<Element> opts=e.select("option");
                List<String> names=new ArrayList<>();int selected=0;for(Element o:opts){if(o.hasAttr("selected"))selected=names.size();names.add(o.text());}
                spin.setAdapter(new ArrayAdapter<>(this,android.R.layout.simple_spinner_dropdown_item,names));spin.setSelection(selected);l.addView(spin);
                values.put(name,()->opts.isEmpty()?"":opts.get(spin.getSelectedItemPosition()).attr("value"));continue;
            }
            EditText edit=new EditText(this);edit.setSingleLine(!e.tagName().equals("textarea"));edit.setTextColor(INK);edit.setTextSize(16);edit.setHintTextColor(0xff879791);edit.setTypeface(manrope);edit.setPadding(dp(13),dp(10),dp(13),dp(10));edit.setMinHeight(dp(48));edit.setBackground(tint(PAPER,dp(3)));
            if(type.equals("password"))edit.setInputType(InputType.TYPE_CLASS_TEXT|InputType.TYPE_TEXT_VARIATION_PASSWORD);
            if(type.equals("number"))edit.setInputType(InputType.TYPE_CLASS_NUMBER);
            if(type.equals("email"))edit.setInputType(InputType.TYPE_CLASS_TEXT|InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS);
            if(type.equals("date")||type.equals("datetime-local")){
                edit.setFocusable(false);
                edit.setOnClickListener(v->pickDate(edit,type.equals("datetime-local")));
            }
            edit.setHint(type.equals("date")?"YYYY-MM-DD":type.equals("datetime-local")?"YYYY-MM-DDTHH:MM":title);
            edit.setText(e.tagName().equals("textarea")?e.text():e.attr("value"));LinearLayout.LayoutParams fieldParams=new LinearLayout.LayoutParams(-1,-2);fieldParams.setMargins(0,0,0,dp(8));l.addView(edit,fieldParams);
            values.put(name,()->edit.getText().toString());
        }
        Element submit=f.selectFirst("button");if(submit==null)return;
        button(l,submit.text(),()->{
            Map<String,String> data=new LinkedHashMap<>();for(Map.Entry<String,Value> field:values.entrySet())data.put(field.getKey(),field.getValue().get());
            if(f.attr("method").equalsIgnoreCase("post"))load(path,data,attachments.get(file[0]),true);
            else{Uri.Builder uri=new Uri.Builder().path("/");for(Map.Entry<String,String> entry:data.entrySet())uri.appendQueryParameter(entry.getKey(),entry.getValue());load(uri.build().toString(),null,null,true);}
        });
    }
    private void pickDate(EditText field,boolean withTime){
        Calendar utc=Calendar.getInstance(TimeZone.getTimeZone("UTC"));
        new DatePickerDialog(this,(view,year,month,day)->{
            String date=String.format(Locale.ROOT,"%04d-%02d-%02d",year,month+1,day);
            if(!withTime){field.setText(date);return;}
            new TimePickerDialog(this,(clock,hour,minute)->field.setText(String.format(Locale.ROOT,"%sT%02d:%02d",date,hour,minute)),
                utc.get(Calendar.HOUR_OF_DAY),utc.get(Calendar.MINUTE),true).show();
        },utc.get(Calendar.YEAR),utc.get(Calendar.MONTH),utc.get(Calendar.DAY_OF_MONTH)).show();
    }
    @Override protected void onActivityResult(int req,int res,Intent data){super.onActivityResult(req,res,data);if(req==14&&res==RESULT_OK&&data!=null&&picker!=null){attachments.put(picker,data.getData());picker.setText("File selected");}}
    private void startChatRefresh(){timer.removeCallbacks(chatRefresh);if(path.contains("p=chat")&&!path.contains("before="))timer.postDelayed(chatRefresh,6000);}
    @Override protected void onResume(){super.onResume();resumed=true;NativeAlerts.refreshAsync(this);startChatRefresh();timer.removeCallbacks(notificationRefresh);timer.postDelayed(notificationRefresh,45_000);}
    @Override protected void onPause(){resumed=false;timer.removeCallbacks(notificationRefresh);timer.removeCallbacks(chatRefresh);super.onPause();}
    @Override public void onBackPressed(){if(history.isEmpty())super.onBackPressed();else load(history.pop(),null,null,false);}
    @Override protected void onSaveInstanceState(Bundle b){super.onSaveInstanceState(b);b.putString("page",path);}
    @Override protected void onDestroy(){timer.removeCallbacksAndMessages(null);io.shutdownNow();super.onDestroy();}
}
