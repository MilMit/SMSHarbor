package io.smsharbor.gateway

import io.smsharbor.common.CryptoHelper
import org.json.JSONArray
import org.json.JSONObject
import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL
import java.util.UUID

/**
 * Outbound HTTPS client for SMSHarbor Gateway (TLS 1.2+ with standard certificate validation).
 */
class GatewayHttpClient(
    private val baseUrl: String,
    private val deviceId: String,
    private val hmacSecret: String
) {
    data class ClaimedJob(
        val jobId: String,
        val leaseToken: String,
        val leaseGeneration: Int,
        val recipient: String,
        val body: String,
        val simId: String?
    )

    data class SimReport(
        val appSimKey: String,
        val slotIndex: Int,
        val displayLabel: String,
        val carrierName: String,
        val isEsim: Boolean = false,
        val balanceToman: Int? = null
    )

    fun sendHeartbeat(
        healthState: String,
        batteryPct: Int,
        charging: Boolean,
        simBalanceToman: Int? = null,
        carrierName: String? = null,
        simsList: List<SimReport> = emptyList()
    ): Boolean {
        val payload = JSONObject().apply {
            put("health_state", healthState)
            put("battery_pct", batteryPct)
            put("is_charging", charging)
            put("service_running", true)
            if (simsList.isNotEmpty()) {
                val sims = JSONArray()
                for (s in simsList) {
                    sims.put(JSONObject().apply {
                        put("app_sim_key", s.appSimKey)
                        put("slot_index", s.slotIndex)
                        put("display_label", s.displayLabel)
                        put("carrier_name", s.carrierName)
                        put("is_esim", s.isEsim)
                        if (s.balanceToman != null) {
                            put("balance_amount", s.balanceToman)
                            put("balance_currency", "Toman")
                        }
                    })
                }
                put("sims", sims)
            } else if (simBalanceToman != null) {
                val sims = JSONArray().put(JSONObject().apply {
                    put("app_sim_key", "slot_0")
                    put("slot_index", 0)
                    put("carrier_name", carrierName ?: "SIM1")
                    put("balance_amount", simBalanceToman)
                    put("balance_currency", "Toman")
                })
                put("sims", sims)
            }
        }.toString()
        val (code, _) = postSigned("/api/v1/devices/$deviceId/heartbeat", payload)
        return code in 200..299
    }

    fun claimJobs(limit: Int = 5): List<ClaimedJob> {
        val payload = JSONObject().put("limit", limit).toString()
        val (code, resp) = postSigned("/api/v1/devices/$deviceId/jobs/claim", payload)
        if (code != 200) return emptyList()
        val arr = JSONObject(resp).optJSONArray("jobs") ?: return emptyList()
        val list = ArrayList<ClaimedJob>(arr.length())
        for (i in 0 until arr.length()) {
            val o = arr.getJSONObject(i)
            list.add(ClaimedJob(
                jobId = o.getString("job_id"),
                leaseToken = o.getString("lease_token"),
                leaseGeneration = o.getInt("lease_generation"),
                recipient = o.getString("recipient"),
                body = o.getString("body"),
                simId = if (o.isNull("sim_id")) null else o.optString("sim_id")
            ))
        }
        return list
    }

    fun ackJob(jobId: String, leaseToken: String, generation: Int): Boolean {
        val payload = JSONObject().apply {
            put("lease_token", leaseToken)
            put("lease_generation", generation)
        }.toString()
        val (code, _) = postSigned("/api/v1/devices/$deviceId/jobs/$jobId/ack", payload)
        return code == 200
    }

    fun uploadEvents(events: List<Triple<String, String, Int>>, reasons: Map<String, String?> = emptyMap()): Boolean {
        if (events.isEmpty()) return true
        val arr = JSONArray()
        for ((jobId, state, gen) in events) {
            arr.put(JSONObject().apply {
                put("message_id", jobId)
                put("state", state)
                put("lease_generation", gen)
                val r = reasons[jobId]
                if (!r.isNullOrBlank()) {
                    put("meta", JSONObject().put("reason", r))
                }
            })
        }
        val payload = JSONObject().put("events", arr).toString()
        val (code, _) = postSigned("/api/v1/devices/$deviceId/events", payload)
        return code in 200..299
    }

    fun uploadInboundSms(sender: String, body: String): Boolean {
        val payload = JSONObject().apply {
            put("sender", sender)
            put("body", body)
        }.toString()
        val (code, _) = postSigned("/api/v1/devices/$deviceId/inbound", payload)
        return code in 200..299
    }

    private fun postSigned(path: String, body: String): Pair<Int, String> {
        val ts = (System.currentTimeMillis() / 1000L).toString()
        val nonce = UUID.randomUUID().toString().replace("-", "")
        val sig = CryptoHelper.signDeviceRequest("POST", path, ts, nonce, body, hmacSecret)
        val url = URL(baseUrl.trimEnd('/') + path)
        val conn = (url.openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            connectTimeout = 10_000
            readTimeout = 15_000
            doOutput = true
            setRequestProperty("Content-Type", "application/json; charset=utf-8")
            setRequestProperty("X-SMSHarbor-Timestamp", ts)
            setRequestProperty("X-SMSHarbor-Nonce", nonce)
            setRequestProperty("X-SMSHarbor-Signature", sig)
        }
        OutputStreamWriter(conn.outputStream, Charsets.UTF_8).use { it.write(body) }
        val code = conn.responseCode
        val stream = if (code in 200..299) conn.inputStream else conn.errorStream
        val text = stream?.bufferedReader()?.use { it.readText() } ?: ""
        conn.disconnect()
        return code to text
    }
}
