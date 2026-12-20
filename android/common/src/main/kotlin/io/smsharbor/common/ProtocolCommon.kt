package io.smsharbor.common

import java.nio.charset.StandardCharsets
import java.security.MessageDigest
import javax.crypto.Mac
import javax.crypto.spec.SecretKeySpec
import kotlin.math.ceil

object PhoneNormalizer {
    private val persianDigits = charArrayOf('۰','۱','۲','۳','۴','۵','۶','۷','۸','۹')
    private val arabicDigits = charArrayOf('٠','١','٢','٣','٤','٥','٦','٧','٨','٩')

    fun normalize(raw: String, defaultRegion: String = "IR"): String {
        val sb = StringBuilder(raw.length)
        for (ch in raw.trim()) {
            val pIdx = persianDigits.indexOf(ch)
            val aIdx = arabicDigits.indexOf(ch)
            when {
                pIdx >= 0 -> sb.append(('0'.code + pIdx).toChar())
                aIdx >= 0 -> sb.append(('0'.code + aIdx).toChar())
                ch in '0'..'9' || ch == '+' -> sb.append(ch)
            }
        }
        var s = sb.toString()
        if (s.startsWith("00")) {
            s = "+" + s.substring(2)
        }
        if (defaultRegion.equals("IR", ignoreCase = true)) {
            if (Regex("^09\\d{9}$").matches(s)) return "+98" + s.substring(1)
            if (Regex("^9\\d{9}$").matches(s)) return "+98$s"
            if (Regex("^989\\d{9}$").matches(s)) return "+$s"
        }
        require(Regex("^\\+[1-9]\\d{6,14}$").matches(s)) { "Invalid phone number: $raw" }
        return s
    }

    data class SegmentEstimate(val encoding: String, val segments: Int, val chars: Int)

    fun estimateSegments(text: String): SegmentEstimate {
        val gsm7Basic = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞ ÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà"
        val gsm7Ext = "^{}\\[~]|€"
        var isGsm7 = true
        var septets = 0
        for (ch in text) {
            when {
                gsm7Basic.indexOf(ch) >= 0 -> septets += 1
                gsm7Ext.indexOf(ch) >= 0 -> septets += 2
                else -> {
                    isGsm7 = false
                    break
                }
            }
        }
        return if (isGsm7) {
            val seg = if (septets <= 160) 1 else ceil(septets / 153.0).toInt()
            SegmentEstimate("GSM-7", maxOf(1, seg), text.length)
        } else {
            val seg = if (text.length <= 70) 1 else ceil(text.length / 67.0).toInt()
            SegmentEstimate("UCS-2", maxOf(1, seg), text.length)
        }
    }
}

object CryptoHelper {
    fun sha256Hex(data: String): String {
        val digest = MessageDigest.getInstance("SHA-256").digest(data.toByteArray(StandardCharsets.UTF_8))
        return digest.joinToString("") { "%02x".format(it) }
    }

    fun signDeviceRequest(method: String, path: String, timestamp: String, nonce: String, body: String, secret: String): String {
        val canonical = "${method.uppercase()}\n$path\n$timestamp\n$nonce\n${sha256Hex(body)}"
        val mac = Mac.getInstance("HmacSHA256")
        mac.init(SecretKeySpec(secret.toByteArray(StandardCharsets.UTF_8), "HmacSHA256"))
        return mac.doFinal(canonical.toByteArray(StandardCharsets.UTF_8)).joinToString("") { "%02x".format(it) }
    }
}

enum class HealthState {
    HEALTHY,
    DEGRADED,
    OFFLINE,
    STOPPED,
    WAITING_FOR_PERMISSION,
    WAITING_FOR_UNLOCK,
    WAITING_FOR_USER_ACTIVATION,
    NO_SIM,
    NETWORK_ERROR,
    AUTHENTICATION_ERROR,
    SAFE_MODE,
    UNSUPPORTED
}
