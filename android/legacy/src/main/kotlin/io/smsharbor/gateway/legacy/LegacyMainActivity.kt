package io.smsharbor.gateway.legacy

import android.os.Bundle
import android.widget.TextView
import androidx.appcompat.app.AppCompatActivity
import io.smsharbor.common.PhoneNormalizer

class LegacyMainActivity : AppCompatActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val tv = TextView(this).apply {
            val est = PhoneNormalizer.estimateSegments("SMSHarbor Legacy Gateway (API 23-25)")
            text = "SMSHarbor Legacy Gateway\nEncoding: ${est.encoding}"
            setPadding(48, 48, 48, 48)
        }
        setContentView(tv)
    }
}
