package in.ashki.azenta;
import android.content.*;
import android.database.*;
import android.net.Uri;
import android.os.ParcelFileDescriptor;
import android.provider.OpenableColumns;
import java.io.*;

public final class UpdateFile extends ContentProvider {
    @Override public boolean onCreate(){return true;}
    private File file(Uri uri){
        if(!"/workspace-update.apk".equals(uri.getPath()))throw new IllegalArgumentException();
        return new File(getContext().getCacheDir(),"workspace-update.apk");
    }
    @Override public String getType(Uri u){file(u);return "application/vnd.android.package-archive";}
    @Override public ParcelFileDescriptor openFile(Uri u,String mode)throws FileNotFoundException {
        if(!"r".equals(mode))throw new SecurityException();return ParcelFileDescriptor.open(file(u),ParcelFileDescriptor.MODE_READ_ONLY);
    }
    @Override public Cursor query(Uri u,String[] p,String s,String[] a,String o){
        File f=file(u);String[] columns=p!=null?p:new String[]{OpenableColumns.DISPLAY_NAME,OpenableColumns.SIZE};
        MatrixCursor c=new MatrixCursor(columns);MatrixCursor.RowBuilder row=c.newRow();
        for(String key:columns)row.add(OpenableColumns.SIZE.equals(key)?f.length():OpenableColumns.DISPLAY_NAME.equals(key)?f.getName():null);
        return c;
    }
    @Override public Uri insert(Uri u,ContentValues v){throw new UnsupportedOperationException();}
    @Override public int update(Uri u,ContentValues v,String s,String[] a){throw new UnsupportedOperationException();}
    @Override public int delete(Uri u,String s,String[] a){throw new UnsupportedOperationException();}
}

