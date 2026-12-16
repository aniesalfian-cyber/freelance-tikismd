package id.tikismd.kurir;

import android.os.Bundle;

import com.getcapacitor.BridgeActivity;

public class MainActivity extends BridgeActivity {
    @Override
    public void onCreate(Bundle savedInstanceState) {
        registerPlugin(HsmNativeTrackerPlugin.class);
        super.onCreate(savedInstanceState);
    }
}
