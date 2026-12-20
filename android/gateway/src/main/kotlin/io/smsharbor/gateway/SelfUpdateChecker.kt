package io.smsharbor.gateway

import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL

object SelfUpdateChecker {
    data class UpdateInfo(val version: String, val downloadUrl: String, val sha256: String)

    fun checkManifest(manifestUrl: String, currentVersion: String): UpdateInfo? {
        return try {
            val conn = (URL(manifestUrl).openConnection() as HttpURLConnection).apply {
                connectTimeout = 5000
                readTimeout = 5000
            }
            if (conn.responseCode != 200) return null
            val body = conn.inputStream.bufferedReader().use { it.readText() }
            val json = JSONObject(body)
            val latest = json.optString("version", currentVersion)
            if (latest == currentVersion) return null
            UpdateInfo(latest, json.optString("url", ""), json.optString("sha256", ""))
        } catch (_: Exception) {
            null
        }
    }
}
