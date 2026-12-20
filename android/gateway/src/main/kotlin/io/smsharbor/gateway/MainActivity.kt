package io.smsharbor.gateway

import android.Manifest
import android.animation.ObjectAnimator
import android.animation.ValueAnimator
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.telephony.SubscriptionManager
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import androidx.appcompat.app.AlertDialog
import androidx.appcompat.app.AppCompatActivity
import androidx.core.app.ActivityCompat
import androidx.core.content.ContextCompat
import io.smsharbor.common.GatewayJournalDb
import org.json.JSONObject
import java.io.OutputStreamWriter
import java.net.HttpURLConnection
import java.net.URL

class MainActivity : AppCompatActivity() {
    private lateinit var journal: GatewayJournalDb
    private lateinit var statusView: TextView
    private lateinit var urlInput: EditText
    private lateinit var devIdInput: EditText
    private lateinit var secretInput: EditText
    private var lanServer: LocalLanServer? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        journal = GatewayJournalDb(this)

        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(40, 40, 40, 40)
            setBackgroundColor(Color.parseColor("#DCEBFA"))
        }

        val header = TextView(this).apply {
            text = "SMSHarbor Gateway\nYour SIM. Your Messages. Your Control."
            textSize = 19f
            setTextColor(Color.WHITE)
            setPadding(36, 32, 36, 32)
            background = GradientDrawable(
                GradientDrawable.Orientation.TL_BR,
                intArrayOf(Color.parseColor("#1677D2"), Color.parseColor("#0FAEB8"))
            ).apply { cornerRadius = 32f }
        }
        val statusCard = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
            setPadding(28, 22, 28, 22)
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { topMargin = 20; bottomMargin = 16 }
            background = GradientDrawable().apply {
                setColor(Color.WHITE)
                cornerRadius = 28f
                setStroke(2, Color.parseColor("#E2ECF5"))
            }
        }
        val pulseDot = View(this).apply {
            layoutParams = LinearLayout.LayoutParams(24, 24).apply { marginEnd = 20 }
            val isRun = (journal.getKv("desired_state") ?: "STOPPED") == "RUNNING"
            background = GradientDrawable().apply {
                shape = GradientDrawable.OVAL
                setColor(Color.parseColor(if (isRun) "#10B981" else "#F59E0B"))
            }
        }
        ObjectAnimator.ofFloat(pulseDot, View.ALPHA, 1f, 0.35f).apply {
            duration = 950L
            repeatMode = ValueAnimator.REVERSE
            repeatCount = ValueAnimator.INFINITE
            start()
        }
        statusView = TextView(this).apply {
            val state = journal.getKv("health_state") ?: "STOPPED"
            val exitReason = journal.getKv("last_exit_reason") ?: "none"
            text = "Health: $state · Desired: ${journal.getKv("desired_state") ?: "STOPPED"}\nLast Exit: $exitReason"
            setTextColor(Color.parseColor("#12263A"))
            textSize = 13.5f
        }
        statusCard.addView(pulseDot)
        statusCard.addView(statusView)

        val pastePairBtn = Button(this).apply {
            text = "Paste Pairing Link & Auto-Pair"
            setOnClickListener {
                val cm = getSystemService(Context.CLIPBOARD_SERVICE) as ClipboardManager
                val clip = cm.primaryClip?.getItemAt(0)?.text?.toString()?.trim() ?: ""
                if (clip.startsWith("smsharbor://pair")) {
                    pairFromUri(Uri.parse(clip))
                } else {
                    statusView.text = "Clipboard does not contain smsharbor://pair?..."
                }
            }
        }

        urlInput = EditText(this).apply {
            hint = "https://your-server.example"
            setText(journal.getKv("server_url") ?: "")
        }
        devIdInput = EditText(this).apply {
            hint = "Device ID (auto-filled on pair)"
            setText(journal.getKv("device_id") ?: "")
        }
        secretInput = EditText(this).apply {
            hint = "Device HMAC Secret (auto-filled on pair)"
            setText(journal.getKv("hmac_secret") ?: "")
        }
        val saveCfgBtn = Button(this).apply {
            text = "Save Credentials Manually"
            setOnClickListener {
                journal.setKv("server_url", urlInput.text.toString().trim())
                journal.setKv("device_id", devIdInput.text.toString().trim())
                journal.setKv("hmac_secret", secretInput.text.toString().trim())
                statusView.text = "Credentials saved locally."
            }
        }

        val startBtn = Button(this).apply {
            text = "Start Gateway Service"
            setOnClickListener {
                val i = Intent(this@MainActivity, SMSHarborGatewayService::class.java).setAction(SMSHarborGatewayService.ACTION_START)
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) startForegroundService(i) else startService(i)
            }
        }
        val stopBtn = Button(this).apply {
            text = "Stop Gateway Service"
            setOnClickListener {
                startService(Intent(this@MainActivity, SMSHarborGatewayService::class.java).setAction(SMSHarborGatewayService.ACTION_STOP))
            }
        }
        val ussdBtn = Button(this).apply {
            text = "Check SIM Balance (USSD)"
            setOnClickListener {
                if (ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.CALL_PHONE) != PackageManager.PERMISSION_GRANTED) {
                    ActivityCompat.requestPermissions(this@MainActivity, arrayOf(Manifest.permission.CALL_PHONE), 201)
                    return@setOnClickListener
                }
                if (ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
                    statusView.text = "Grant READ_PHONE_STATE first."
                    return@setOnClickListener
                }
                val sm = getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as SubscriptionManager
                val firstSim = sm.activeSubscriptionInfoList?.firstOrNull()
                if (firstSim == null) {
                    statusView.text = "No active SIM found."
                    return@setOnClickListener
                }
                val code = UssdBalanceChecker.defaultUssdForCarrier(firstSim.carrierName?.toString() ?: "")
                statusView.text = "Running USSD $code..."
                UssdBalanceChecker.checkBalance(this@MainActivity, firstSim.subscriptionId, code) { amt, raw ->
                    if (amt != null) {
                        journal.setKv("sim_balance", amt.toString())
                        journal.setKv("sim_balance_slot_${firstSim.simSlotIndex}", amt.toString())
                        val sUrl = journal.getKv("server_url")
                        val dId = journal.getKv("device_id")
                        val sec = journal.getKv("hmac_secret")
                        if (!sUrl.isNullOrBlank() && !dId.isNullOrBlank() && !sec.isNullOrBlank()) {
                            Thread {
                                try {
                                    GatewayHttpClient(sUrl, dId, sec).sendHeartbeat("HEALTHY", 100, false, amt, firstSim.carrierName?.toString())
                                } catch (_: Exception) {}
                            }.start()
                        }
                    }
                    statusView.text = "USSD ($code): ${amt ?: "?"} | $raw"
                }
            }
        }

        val batterySettingsBtn = Button(this).apply {
            text = "OEM Battery Setup Wizard"
            setOnClickListener {
                val g = BatterySetupWizard.guidanceForCurrentDevice()
                AlertDialog.Builder(this@MainActivity)
                    .setTitle("Battery Setup (${g.vendor})")
                    .setMessage(g.steps.joinToString("\n\n• ", prefix = "• "))
                    .setPositiveButton("Open Battery Settings") { _, _ ->
                        val intent = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M) {
                            Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS)
                        } else {
                            Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS).apply {
                                data = Uri.fromParts("package", packageName, null)
                            }
                        }
                        startActivity(intent)
                    }
                    .setNegativeButton("Close", null)
                    .show()
            }
        }

        val lanBtn = Button(this).apply {
            text = "Start Local LAN Mode (mDNS)"
            setOnClickListener {
                if (lanServer == null) {
                    val dId = journal.getKv("device_id") ?: "smsharbor-gw"
                    val srv = LocalLanServer(this@MainActivity, dId)
                    Thread {
                        try {
                            srv.start(java.net.InetAddress.getByName("0.0.0.0"))
                            lanServer = srv
                            runOnUiThread {
                                text = "Stop Local LAN Mode"
                                statusView.text = "Local LAN mDNS active (_smsharbor._tcp)"
                            }
                        } catch (e: Exception) {
                            runOnUiThread { statusView.text = "LAN start failed: ${e.message}" }
                        }
                    }.start()
                } else {
                    lanServer?.stop()
                    lanServer = null
                    text = "Start Local LAN Mode (mDNS)"
                    statusView.text = "Local LAN Mode stopped."
                }
            }
        }

        val guidance = BatterySetupWizard.guidanceForCurrentDevice()
        val simsSummary = readActiveSimsSummary()
        val oemView = TextView(this).apply {
            text = "\nActive SIMs:\n$simsSummary\n\nBattery Setup (${guidance.vendor}):\n- " + guidance.steps.joinToString("\n- ")
        }

        fun styleBtn(b: Button, hex: String) {
            b.setTextColor(Color.WHITE)
            b.isAllCaps = false
            b.textSize = 14.5f
            b.background = GradientDrawable().apply {
                setColor(Color.parseColor(hex))
                cornerRadius = 24f
            }
            b.layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { topMargin = 12 }
            b.setOnTouchListener { v, ev ->
                when (ev.action) {
                    MotionEvent.ACTION_DOWN -> v.animate().scaleX(0.97f).scaleY(0.97f).setDuration(80).start()
                    MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> v.animate().scaleX(1f).scaleY(1f).setDuration(140).start()
                }
                false
            }
        }
        styleBtn(pastePairBtn, "#0FAEB8")
        styleBtn(saveCfgBtn, "#475569")
        styleBtn(startBtn, "#10B981")
        styleBtn(stopBtn, "#EF4444")
        styleBtn(ussdBtn, "#1677D2")
        styleBtn(lanBtn, "#0284C7")
        styleBtn(batterySettingsBtn, "#334155")

        fun row2(a: View, b: View): LinearLayout = LinearLayout(this).apply {
            orientation = LinearLayout.HORIZONTAL
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { topMargin = 10 }
            (a.layoutParams as? LinearLayout.LayoutParams ?: LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)).apply {
                width = 0; weight = 1f; marginEnd = 8; topMargin = 0
            }.also { a.layoutParams = it }
            (b.layoutParams as? LinearLayout.LayoutParams ?: LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.WRAP_CONTENT, 1f)).apply {
                width = 0; weight = 1f; marginStart = 8; topMargin = 0
            }.also { b.layoutParams = it }
            addView(a)
            addView(b)
        }

        val logConsole = TextView(this).apply {
            typeface = Typeface.MONOSPACE
            textSize = 11.5f
            setTextColor(Color.parseColor("#7DD3FC"))
            setPadding(24, 20, 24, 20)
            background = GradientDrawable().apply {
                setColor(Color.parseColor("#0B1320"))
                cornerRadius = 22f
            }
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { topMargin = 12 }
        }
        fun refreshLogConsole() {
            val lines = mutableListOf<String>()
            try {
                journal.readableDatabase.rawQuery(
                    "SELECT job_id, local_state, updated_at_ms FROM job_journal ORDER BY updated_at_ms DESC LIMIT 8",
                    null
                ).use { c ->
                    while (c.moveToNext()) {
                        val id = c.getString(0).take(8)
                        val st = c.getString(1)
                        val rsn = journal.getKv("reason:${c.getString(0)}") ?: ""
                        lines.add("• $id [$st] ${if (rsn.isNotBlank()) "— $rsn" else ""}")
                    }
                }
            } catch (_: Exception) {}
            logConsole.text = if (lines.isEmpty()) "Journal Log: No recent jobs yet." else "Recent Journal Log:\n" + lines.joinToString("\n")
        }
        refreshLogConsole()

        val refreshLogBtn = Button(this).apply {
            text = "Refresh Log"
            setOnClickListener { refreshLogConsole() }
        }
        styleBtn(refreshLogBtn, "#334155")

        val credCard = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(24, 18, 24, 18)
            background = GradientDrawable().apply {
                setColor(Color.WHITE)
                cornerRadius = 24f
                setStroke(2, Color.parseColor("#E2ECF5"))
            }
            layoutParams = LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT,
                LinearLayout.LayoutParams.WRAP_CONTENT
            ).apply { topMargin = 14 }
            addView(urlInput)
            addView(devIdInput)
            addView(secretInput)
        }

        root.addView(header)
        root.addView(statusCard)
        root.addView(row2(startBtn, stopBtn))
        root.addView(row2(pastePairBtn, saveCfgBtn))
        root.addView(row2(ussdBtn, lanBtn))
        root.addView(row2(batterySettingsBtn, refreshLogBtn))
        root.addView(credCard)
        root.addView(logConsole)
        root.addView(oemView)

        root.alpha = 0f
        root.translationY = 24f
        setContentView(ScrollView(this).apply { addView(root) })
        root.animate().alpha(1f).translationY(0f).setDuration(280).start()

        intent?.data?.let { uri ->
            if (uri.scheme == "smsharbor" && uri.host == "pair") {
                pairFromUri(uri)
            }
        }
    }

    private fun readActiveSimsSummary(): String {
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
            return "Grant READ_PHONE_STATE permission to inspect SIM slots."
        }
        val sm = getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as SubscriptionManager
        val list = sm.activeSubscriptionInfoList ?: emptyList()
        if (list.isEmpty()) return "No active SIM detected."
        return list.joinToString("\n") { info ->
            "Slot ${info.simSlotIndex + 1}: ${info.carrierName} (subId=${info.subscriptionId})"
        }
    }

    private fun pairFromUri(uri: Uri) {
        val serverUrl = uri.getQueryParameter("url")?.trimEnd('/') ?: return
        val token = uri.getQueryParameter("token") ?: return
        statusView.text = "Pairing with $serverUrl..."
        Thread {
            try {
                val conn = (URL("$serverUrl/api/v1/devices/pair").openConnection() as HttpURLConnection).apply {
                    requestMethod = "POST"
                    doOutput = true
                    setRequestProperty("Content-Type", "application/json; charset=utf-8")
                }
                val payload = JSONObject().apply {
                    put("pairing_token", token)
                    put("name", "${Build.MANUFACTURER} ${Build.MODEL}")
                    put("platform", "android")
                    put("os_version", Build.VERSION.RELEASE)
                    put("app_version", "0.9.0-pre")
                }.toString()
                OutputStreamWriter(conn.outputStream, Charsets.UTF_8).use { it.write(payload) }
                val code = conn.responseCode
                val body = (if (code in 200..299) conn.inputStream else conn.errorStream)?.bufferedReader()?.use { it.readText() } ?: ""
                conn.disconnect()
                runOnUiThread {
                    if (code == 201) {
                        val j = JSONObject(body)
                        val devId = j.getString("device_id")
                        val secret = j.getString("hmac_secret")
                        journal.setKv("server_url", serverUrl)
                        journal.setKv("device_id", devId)
                        journal.setKv("hmac_secret", secret)
                        urlInput.setText(serverUrl)
                        devIdInput.setText(devId)
                        secretInput.setText(secret)
                        val svc = Intent(this, SMSHarborGatewayService::class.java).setAction(SMSHarborGatewayService.ACTION_START)
                        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) startForegroundService(svc) else startService(svc)
                        statusView.text = "Paired & Gateway Started!"
                    } else {
                        statusView.text = "Pairing failed (HTTP $code)"
                    }
                }
            } catch (e: Exception) {
                runOnUiThread { statusView.text = "Pairing error: ${e.message}" }
            }
        }.start()
    }
}
