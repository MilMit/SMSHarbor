package io.smsharbor.manager

import android.os.Bundle
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity

class ManagerActivity : AppCompatActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val tv = TextView(this).apply {
            text = "SMSHarbor Manager (io.smsharbor.manager)\nManage paired Android & jailbroken iOS gateways."
            setPadding(48, 48, 48, 48)
        }
        setContentView(tv)
    }
}
