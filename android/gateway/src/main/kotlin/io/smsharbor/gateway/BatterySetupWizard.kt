package io.smsharbor.gateway

import android.os.Build

object BatterySetupWizard {
    data class OemGuidance(val vendor: String, val steps: List<String>)

    fun guidanceForCurrentDevice(): OemGuidance {
        val mfg = Build.MANUFACTURER.lowercase()
        return when {
            mfg.contains("samsung") -> OemGuidance("Samsung", listOf(
                "Open Settings -> Apps -> SMSHarbor Gateway -> Battery -> Unrestricted.",
                "In Device Care -> Battery -> Background usage limits, add SMSHarbor Gateway to Never sleeping apps."
            ))
            mfg.contains("xiaomi") || mfg.contains("redmi") || mfg.contains("poco") -> OemGuidance("Xiaomi/Redmi/POCO", listOf(
                "Enable Autostart for SMSHarbor Gateway in Security / App permissions.",
                "Set Battery saver to 'No restrictions' for SMSHarbor Gateway."
            ))
            mfg.contains("huawei") || mfg.contains("honor") -> OemGuidance("Huawei/Honor", listOf(
                "Open Settings -> Battery -> App launch -> disable automatic management for SMSHarbor Gateway and enable Auto-launch, Secondary launch, and Run in background."
            ))
            mfg.contains("oppo") || mfg.contains("realme") || mfg.contains("oneplus") -> OemGuidance("Oppo/Realme/OnePlus", listOf(
                "Allow Background activity and Auto-launch in App Management -> Battery usage."
            ))
            mfg.contains("vivo") -> OemGuidance("Vivo", listOf(
                "Enable High background power consumption and Autostart in iManager."
            ))
            else -> OemGuidance(Build.MANUFACTURER, listOf(
                "Open Settings -> Apps -> SMSHarbor Gateway -> Battery -> Unrestricted / Don't optimize."
            ))
        }
    }
}
