package io.smsharbor.gateway

import android.Manifest
import android.app.Activity
import android.app.ActivityManager
import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.net.ConnectivityManager
import android.net.Network
import android.os.BatteryManager
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import android.telephony.SmsManager
import android.telephony.SmsMessage
import android.telephony.SubscriptionManager
import androidx.core.app.NotificationCompat
import androidx.core.content.ContextCompat
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import io.smsharbor.common.GatewayJournalDb
import io.smsharbor.common.HealthState
import java.util.concurrent.Executors
import java.util.concurrent.ScheduledExecutorService
import java.util.concurrent.TimeUnit
import java.util.concurrent.atomic.AtomicBoolean

class SMSHarborGatewayService : Service() {

    companion object {
        const val CHANNEL_ID = "smsharbor_gateway_service"
        const val NOTIF_ID = 1001
        const val ACTION_START = "io.smsharbor.gateway.ACTION_START"
        const val ACTION_PAUSE = "io.smsharbor.gateway.ACTION_PAUSE"
        const val ACTION_STOP = "io.smsharbor.gateway.ACTION_STOP"
        const val ACTION_RECONNECT = "io.smsharbor.gateway.ACTION_RECONNECT"
        const val ACTION_SMS_SENT = "io.smsharbor.gateway.SMS_SENT"
        const val ACTION_SMS_DELIVERED = "io.smsharbor.gateway.SMS_DELIVERED"
    }

    private lateinit var journal: GatewayJournalDb
    private var executor: ScheduledExecutorService? = null
    private val isPaused = AtomicBoolean(false)
    private var networkCallback: ConnectivityManager.NetworkCallback? = null

    private val sentReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) {
            val jobId = intent.getStringExtra("job_id") ?: return
            val partIdx = intent.getIntExtra("part", 0)
            val totalParts = intent.getIntExtra("total_parts", 1)
            val ok = resultCode == Activity.RESULT_OK
            if (!ok) {
                val errCode = intent.getIntExtra("errorCode", -1)
                val base = when (resultCode) {
                    SmsManager.RESULT_ERROR_NO_SERVICE -> "NO_SERVICE"
                    SmsManager.RESULT_ERROR_RADIO_OFF -> "RADIO_OFF"
                    SmsManager.RESULT_ERROR_NULL_PDU -> "NULL_PDU"
                    SmsManager.RESULT_ERROR_GENERIC_FAILURE -> "GENERIC_FAILURE"
                    SmsManager.RESULT_ERROR_LIMIT_EXCEEDED -> "LIMIT_EXCEEDED"
                    else -> "ERROR_$resultCode"
                }
                val reason = if (errCode >= 0) "$base (code=$errCode)" else base
                journal.setKv("reason:$jobId", reason)
            } else {
                journal.setKv("reason:$jobId", "SENT_TO_SMSC")
            }
            journal.recordPartSentResult(jobId, partIdx, totalParts, ok)
        }
    }

    private val deliveredReceiver = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) {
            val jobId = intent.getStringExtra("job_id") ?: return
            if (resultCode == Activity.RESULT_OK) {
                val pdu = intent.getByteArrayExtra("pdu")
                val fmt = intent.getStringExtra("format")
                val tpStatus = if (pdu != null) {
                    try {
                        @Suppress("DEPRECATION")
                        val msg = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.M && fmt != null) {
                            SmsMessage.createFromPdu(pdu, fmt)
                        } else {
                            SmsMessage.createFromPdu(pdu)
                        }
                        msg?.status ?: 0
                    } catch (_: Exception) { 0 }
                } else 0
                if (tpStatus >= 64) {
                    journal.setKv("reason:$jobId", "DELIVERY_FAILED_OR_EXPIRED (tpStatus=$tpStatus)")
                    journal.updateState(jobId, "FAILED")
                } else if (tpStatus < 32) {
                    journal.setKv("reason:$jobId", "DELIVERED_OK")
                    journal.updateState(jobId, "DELIVERED")
                }
            } else {
                journal.setKv("reason:$jobId", "DELIVERY_REPORT_FAILED (rc=$resultCode)")
                journal.updateState(jobId, "FAILED")
            }
        }
    }

    override fun onCreate() {
        super.onCreate()
        journal = GatewayJournalDb(this)
        recordLastExitReason()
        createNotificationChannel()
        val flags = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) Context.RECEIVER_NOT_EXPORTED else 0
        registerReceiver(sentReceiver, IntentFilter(ACTION_SMS_SENT), flags)
        registerReceiver(deliveredReceiver, IntentFilter(ACTION_SMS_DELIVERED), flags)
        registerNetworkMonitor()
    }

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        when (intent?.action) {
            ACTION_STOP -> {
                journal.setKv("desired_state", "STOPPED")
                stopForeground(STOP_FOREGROUND_REMOVE)
                stopSelf()
                return START_NOT_STICKY
            }
            ACTION_PAUSE -> {
                isPaused.set(true)
                journal.setKv("desired_state", "PAUSED")
                updateNotification("Gateway Paused")
                return START_STICKY
            }
            ACTION_RECONNECT -> {
                isPaused.set(false)
                journal.setKv("desired_state", "RUNNING")
                schedulePollLoop()
            }
            else -> {
                isPaused.set(false)
                journal.setKv("desired_state", "RUNNING")
                val pm = getSystemService(Context.POWER_SERVICE) as PowerManager
                val batteryOk = Build.VERSION.SDK_INT < Build.VERSION_CODES.M || pm.isIgnoringBatteryOptimizations(packageName)
                val initialHealth = if (batteryOk) HealthState.HEALTHY else HealthState.DEGRADED
                journal.setKv("health_state", initialHealth.name)
                startForeground(NOTIF_ID, buildNotification("Gateway Active (${initialHealth.name})"))
                val watchdogReq = PeriodicWorkRequestBuilder<RecoveryWorker>(15, TimeUnit.MINUTES).build()
                WorkManager.getInstance(this).enqueueUniquePeriodicWork("smsharbor_watchdog", ExistingPeriodicWorkPolicy.KEEP, watchdogReq)
                schedulePollLoop()
            }
        }
        return START_STICKY
    }

    override fun onDestroy() {
        executor?.shutdownNow()
        unregisterReceiver(sentReceiver)
        unregisterReceiver(deliveredReceiver)
        networkCallback?.let {
            val cm = getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
            cm.unregisterNetworkCallback(it)
        }
        super.onDestroy()
    }

    override fun onBind(intent: Intent?): IBinder? = null

    fun sendSmsWithJournal(jobId: String, recipient: String, body: String, subscriptionId: Int?) {
        val pm = getSystemService(Context.POWER_SERVICE) as PowerManager
        val wl = pm.newWakeLock(PowerManager.PARTIAL_WAKE_LOCK, "SMSHarbor::SendLock")
        wl.acquire(15_000L)
        try {
            journal.updateState(jobId, "SENDING")
            val smsManager = resolveSmsManager(subscriptionId)
            val parts = smsManager.divideMessage(body)
            val sentIntents = ArrayList<PendingIntent>(parts.size)
            val delivIntents = ArrayList<PendingIntent>(parts.size)

            for (i in parts.indices) {
                val piFlags = PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
                val sIntent = Intent(ACTION_SMS_SENT).setPackage(packageName)
                    .putExtra("job_id", jobId).putExtra("part", i).putExtra("total_parts", parts.size)
                val dIntent = Intent(ACTION_SMS_DELIVERED).setPackage(packageName)
                    .putExtra("job_id", jobId).putExtra("part", i)
                sentIntents.add(PendingIntent.getBroadcast(this, (jobId.hashCode() * 31) + i, sIntent, piFlags))
                delivIntents.add(PendingIntent.getBroadcast(this, (jobId.hashCode() * 31) + 100 + i, dIntent, piFlags))
            }
            smsManager.sendMultipartTextMessage(recipient, null, parts, sentIntents, delivIntents)
        } finally {
            if (wl.isHeld) wl.release()
        }
    }

    private fun schedulePollLoop() {
        executor?.shutdownNow()
        executor = Executors.newSingleThreadScheduledExecutor()
        executor?.scheduleWithFixedDelay({
            if (isPaused.get()) return@scheduleWithFixedDelay
            journal.setKv("last_heartbeat_ms", System.currentTimeMillis().toString())
            val url = journal.getKv("server_url") ?: return@scheduleWithFixedDelay
            val devId = journal.getKv("device_id") ?: return@scheduleWithFixedDelay
            val secret = journal.getKv("hmac_secret") ?: return@scheduleWithFixedDelay
            try {
                val client = GatewayHttpClient(url, devId, secret)
                val bm = getSystemService(Context.BATTERY_SERVICE) as BatteryManager
                val pct = bm.getIntProperty(BatteryManager.BATTERY_PROPERTY_CAPACITY)
                val simsList = readActiveSimsForHeartbeat()
                client.sendHeartbeat(HealthState.HEALTHY.name, pct, bm.isCharging, simsList = simsList)

                val pending = journal.pendingUploadEvents()
                if (pending.isNotEmpty()) {
                    val reasons = pending.associate { it.first to journal.getKv("reason:${it.first}") }
                    if (client.uploadEvents(pending, reasons)) {
                        pending.forEach { journal.markUploaded(it.first) }
                    }
                }

                for (job in client.claimJobs(3)) {
                    val partsCount = resolveSmsManager(null).divideMessage(job.body).size
                    journal.recordAcceptedJob(job.jobId, job.leaseToken, job.leaseGeneration, job.recipient, job.body, job.simId, partsCount)
                    if (client.ackJob(job.jobId, job.leaseToken, job.leaseGeneration)) {
                        sendSmsWithJournal(job.jobId, job.recipient, job.body, job.simId?.toIntOrNull())
                    }
                }
            } catch (_: Exception) {
                journal.setKv("health_state", HealthState.NETWORK_ERROR.name)
            }
        }, 1, 15, TimeUnit.SECONDS)
    }

    private fun recordLastExitReason() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.R) {
            val am = getSystemService(Context.ACTIVITY_SERVICE) as ActivityManager
            val reasons = am.getHistoricalProcessExitReasons(packageName, 0, 1)
            if (reasons.isNotEmpty()) {
                journal.setKv("last_exit_reason", reasons[0].reason.toString())
            }
        }
    }

    private fun resolveSmsManager(subscriptionId: Int?): SmsManager {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            val base = getSystemService(SmsManager::class.java)
            if (subscriptionId != null) base.createForSubscriptionId(subscriptionId) else base
        } else {
            @Suppress("DEPRECATION")
            if (subscriptionId != null) SmsManager.getSmsManagerForSubscriptionId(subscriptionId) else SmsManager.getDefault()
        }
    }

    private fun registerNetworkMonitor() {
        val cm = getSystemService(Context.CONNECTIVITY_SERVICE) as ConnectivityManager
        val cb = object : ConnectivityManager.NetworkCallback() {
            override fun onAvailable(network: Network) {
                if (!isPaused.get()) {
                    journal.setKv("network_state", "AVAILABLE")
                }
            }
        }
        networkCallback = cb
        cm.registerDefaultNetworkCallback(cb)
    }

    private fun createNotificationChannel() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            val ch = NotificationChannel(CHANNEL_ID, "SMSHarbor Gateway", NotificationManager.IMPORTANCE_LOW)
            getSystemService(NotificationManager::class.java).createNotificationChannel(ch)
        }
    }

    private fun updateNotification(text: String) {
        getSystemService(NotificationManager::class.java).notify(NOTIF_ID, buildNotification(text))
    }

    private fun buildNotification(text: String): Notification {
        val piFlags = PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        val pausePi = PendingIntent.getService(this, 1, Intent(this, SMSHarborGatewayService::class.java).setAction(ACTION_PAUSE), piFlags)
        val stopPi = PendingIntent.getService(this, 2, Intent(this, SMSHarborGatewayService::class.java).setAction(ACTION_STOP), piFlags)
        return NotificationCompat.Builder(this, CHANNEL_ID)
            .setContentTitle("SMSHarbor Gateway")
            .setContentText(text)
            .setSmallIcon(android.R.drawable.ic_dialog_email)
            .setOngoing(true)
            .addAction(0, "Pause", pausePi)
            .addAction(0, "Stop", stopPi)
            .build()
    }

    private fun readActiveSimsForHeartbeat(): List<GatewayHttpClient.SimReport> {
        if (ContextCompat.checkSelfPermission(this, Manifest.permission.READ_PHONE_STATE) != PackageManager.PERMISSION_GRANTED) {
            return emptyList()
        }
        return try {
            val sm = getSystemService(Context.TELEPHONY_SUBSCRIPTION_SERVICE) as SubscriptionManager
            val subs = sm.activeSubscriptionInfoList ?: return emptyList()
            subs.map { sub ->
                val slot = sub.simSlotIndex.coerceAtLeast(0)
                val carrier = sub.carrierName?.toString()?.takeIf { it.isNotBlank() } ?: "SIM ${slot + 1}"
                val label = sub.displayName?.toString()?.takeIf { it.isNotBlank() } ?: "SIM ${slot + 1}"
                val isEsim = Build.VERSION.SDK_INT >= Build.VERSION_CODES.P && sub.isEmbedded
                val bal = journal.getKv("sim_balance_slot_$slot")?.toIntOrNull()
                    ?: if (slot == 0) journal.getKv("sim_balance")?.toIntOrNull() else null
                GatewayHttpClient.SimReport(
                    appSimKey = "slot_$slot",
                    slotIndex = slot,
                    displayLabel = label,
                    carrierName = carrier,
                    isEsim = isEsim,
                    balanceToman = bal
                )
            }
        } catch (_: Exception) {
            emptyList()
        }
    }
}
