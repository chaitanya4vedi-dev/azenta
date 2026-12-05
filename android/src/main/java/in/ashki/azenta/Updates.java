package in.ashki.azenta;
import android.app.*;
import android.content.*;
import android.content.pm.*;
import android.net.Uri;
import android.provider.Settings;
import android.widget.Toast;
import java.io.*;
import java.net.HttpURLConnection;
import java.security.MessageDigest;
import java.util.Arrays;
import org.json.JSONObject;

final class Updates {
    static void check(Activity activity) {
        new Thread(() -> {
            try {
                HttpURLConnection conn=NativeAlerts.open("/android/release.json",null);
                JSONObject release;
                try {
                    if(conn.getResponseCode()!=200)return;
                    release=new JSONObject(NativeAlerts.read(conn.getInputStream()));
                } finally {conn.disconnect();}
                int code=release.getInt("versionCode");
                if(code<=activity.getPackageManager().getPackageInfo(activity.getPackageName(),0).versionCode)return;
                String hash=release.getString("sha256");
                if(!hash.matches("[a-f0-9]{64}"))return;
                activity.runOnUiThread(() -> {
                    if(activity.isFinishing()||activity.isDestroyed())return;
                    new AlertDialog.Builder(activity).setTitle("Update Azenta").setMessage("Version "+release.optString("versionName")+" is available.")
                        .setNegativeButton("Later",null).setPositiveButton("Update",(d,w)->download(activity,code,hash)).show();
                });
            } catch(Exception ignored){ /* The workspace remains usable during an update outage. */ }
        },"azenta-update-check").start();
    }
    private static void download(Activity a,int code,String hash){
        if(!a.getPackageManager().canRequestPackageInstalls()){
            Toast.makeText(a,"Allow Azenta to install its update, then reopen the app.",Toast.LENGTH_LONG).show();
            a.startActivity(new Intent(Settings.ACTION_MANAGE_UNKNOWN_APP_SOURCES,Uri.parse("package:"+a.getPackageName())));return;
        }
        Toast.makeText(a,"Downloading update",Toast.LENGTH_SHORT).show();
        new Thread(()->{
            try{
                File part=File.createTempFile("azenta-", ".part",a.getCacheDir());
                try{
                    HttpURLConnection conn=NativeAlerts.open("/android/azenta-"+code+".apk",null);
                    MessageDigest digest=MessageDigest.getInstance("SHA-256");
                    try{
                        if(conn.getResponseCode()!=200)throw new IOException();
                        try(InputStream in=conn.getInputStream();OutputStream out=new FileOutputStream(part)){
                            byte[] buffer=new byte[32768]; int count; long total=0;
                            while((count=in.read(buffer))!=-1){total+=count;if(total>128L*1024*1024)throw new IOException();digest.update(buffer,0,count);out.write(buffer,0,count);}
                        }
                    } finally{conn.disconnect();}
                    StringBuilder hex=new StringBuilder(); for(byte b:digest.digest())hex.append(String.format(java.util.Locale.ROOT,"%02x",b));
                    if(!hex.toString().equals(hash))throw new IOException();
                    File apk=new File(a.getCacheDir(),"workspace-update.apk");
                    if(!part.renameTo(apk))throw new IOException();
                    PackageManager pm=a.getPackageManager();
                    PackageInfo next=pm.getPackageArchiveInfo(apk.getAbsolutePath(),PackageManager.GET_SIGNATURES);
                    PackageInfo current=pm.getPackageInfo(a.getPackageName(),PackageManager.GET_SIGNATURES);
                    if(next==null || next.versionCode!=code || !current.packageName.equals(next.packageName) ||
                        next.signatures==null || !Arrays.equals(current.signatures,next.signatures))throw new IOException();
                    Uri uri=Uri.parse("content://"+a.getPackageName()+".update/workspace-update.apk");
                    a.runOnUiThread(()->{if(!a.isFinishing()&&!a.isDestroyed())a.startActivity(new Intent(Intent.ACTION_VIEW)
                        .setDataAndType(uri,"application/vnd.android.package-archive").addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION));});
                } finally{part.delete();}
            }catch(Exception e){a.runOnUiThread(()->Toast.makeText(a,"Update could not be verified or installed.",Toast.LENGTH_LONG).show());}
        },"azenta-update-download").start();
    }
}

