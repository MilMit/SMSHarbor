package io.smsharbor.sdk

import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL

class SMSHarborClient(private val baseUrl: String, private val apiKey: String) {
    fun send(recipient: String, body: String, idempotencyKey: String): Pair<Int, String> {
        val url = URL("${baseUrl.trimEnd('/')}/api/v1/messages")
        val conn = (url.openConnection() as HttpURLConnection).apply {
            requestMethod = "POST"
            doOutput = true
            setRequestProperty("Authorization", "Bearer $apiKey")
            setRequestProperty("Content-Type", "application/json; charset=utf-8")
            setRequestProperty("Idempotency-Key", idempotencyKey)
        }
        val payload = "{\"recipient\":\"$recipient\",\"body\":\"${body.replace("\"", "\\\"")}\",\"transport\":\"sms\"}"
        OutputStreamWriter(conn.outputStream, Charsets.UTF_8).use { it.write(payload) }
        val code = conn.responseCode
        val resp = (if (code in 200..299) conn.inputStream else conn.errorStream)?.bufferedReader()?.use { it.readText() } ?: ""
        conn.disconnect()
        return code to resp
    }
}
