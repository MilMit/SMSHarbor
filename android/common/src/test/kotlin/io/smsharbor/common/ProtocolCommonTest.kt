package io.smsharbor.common

import org.junit.Assert.assertEquals
import org.junit.Test

class ProtocolCommonTest {
    @Test
    fun testIranianPhoneNormalization() {
        assertEquals("+989123456789", PhoneNormalizer.normalize("09123456789"))
        assertEquals("+989123456789", PhoneNormalizer.normalize("00989123456789"))
        assertEquals("+989123456789", PhoneNormalizer.normalize("۰۹۱۲۳۴۵۶۷۸۹"))
        assertEquals("+989123456789", PhoneNormalizer.normalize("+98 912 345 6789"))
    }

    @Test
    fun testSegmentEstimation() {
        val gsm = PhoneNormalizer.estimateSegments("Hello SMSHarbor")
        assertEquals("GSM-7", gsm.encoding)
        assertEquals(1, gsm.segments)

        val fa = PhoneNormalizer.estimateSegments("سلام دنیای پیامک")
        assertEquals("UCS-2", fa.encoding)
        assertEquals(1, fa.segments)
    }

    @Test
    fun testCanonicalDeviceHmac() {
        val sig = CryptoHelper.signDeviceRequest(
            "POST",
            "/api/v1/devices/dev_01/heartbeat",
            "1766232000",
            "nonce_abc123456",
            "{\"battery_pct\":85,\"charging\":true}",
            "test_device_secret_do_not_use_in_prod"
        )
        assertEquals(64, sig.length)
    }

    @Test
    fun testBackoffSafeModeThreshold() {
        val bp = BackoffPolicy(baseMs = 1000L, maxMs = 16000L, safeModeThreshold = 3)
        val (_, safe1) = bp.recordFailure()
        val (_, safe2) = bp.recordFailure()
        val (_, safe3) = bp.recordFailure()
        assertEquals(false, safe1)
        assertEquals(false, safe2)
        assertEquals(true, safe3)
        bp.recordSuccess()
        val (_, safeAfterReset) = bp.recordFailure()
        assertEquals(false, safeAfterReset)
    }
}
