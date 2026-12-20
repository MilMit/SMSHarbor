package io.smsharbor.gateway

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.telephony.TelephonyManager
import androidx.core.content.ContextCompat

/**
 * Owner-triggered USSD balance checker for Android 8.0+ (API 26+).
 * Parses Persian/English numeric balance from operator USSD response.
 */
object UssdBalanceChecker {
    fun defaultUssdForCarrier(carrierName: String): String {
        val c = carrierName.lowercase()
        return when {
            c.contains("irancell") || c.contains("mtn") -> "*141*1#"
            c.contains("mci") || c.contains("hamrah") -> "*10*121#"
            c.contains("rightel") -> "*140#"
            else -> "*140#"
        }
    }

    fun checkBalance(context: Context, subscriptionId: Int, ussdCode: String, callback: (Int?, String) -> Unit) {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.O) {
            callback(null, "USSD API requires Android 8.0+")
            return
        }
        if (ContextCompat.checkSelfPermission(context, Manifest.permission.CALL_PHONE) != PackageManager.PERMISSION_GRANTED) {
            callback(null, "CALL_PHONE permission required for USSD")
            return
        }
        val tm = (context.getSystemService(Context.TELEPHONY_SERVICE) as TelephonyManager).createForSubscriptionId(subscriptionId)
        tm.sendUssdRequest(ussdCode, object : TelephonyManager.UssdResponseCallback() {
            override fun onReceiveUssdResponse(telephonyManager: TelephonyManager, request: String, response: CharSequence) {
                val parsed = parseBalanceNumber(response.toString())
                callback(parsed, response.toString())
            }

            override fun onReceiveUssdResponseFailed(telephonyManager: TelephonyManager, request: String, failureCode: Int) {
                callback(null, "USSD failed (code=$failureCode)")
            }
        }, Handler(Looper.getMainLooper()))
    }

    fun parseBalanceNumber(text: String): Int? {
        val ascii = text.replace('۰','0').replace('۱','1').replace('۲','2').replace('۳','3')
            .replace('۴','4').replace('۵','5').replace('۶','6').replace('۷','7').replace('۸','8').replace('۹','9')
            .replace("٠","0").replace("١","1").replace("٢","2").replace("٣","3").replace("٤","4")
            .replace("٥","5").replace("٦","6").replace("٧","7").replace("٨","8").replace("٩","9")
            .replace(",", "").replace("،", "")
        val m = Regex("(\\d{2,9})").find(ascii) ?: return null
        val raw = m.groupValues[1].toIntOrNull() ?: return null
        val isRial = ascii.contains("ریال") || ascii.lowercase().contains("rial")
        return if (isRial) raw / 10 else raw
    }
}
