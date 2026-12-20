package io.smsharbor.gateway

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.os.Build
import android.os.UserManager
import android.provider.Telephony
import androidx.work.ExistingWorkPolicy
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.Worker
import androidx.work.WorkerParameters
import io.smsharbor.common.GatewayJournalDb

class BootReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val journal = GatewayJournalDb(context)
        if (journal.getKv("desired_state") != "RUNNING") return
        val um = context.getSystemService(Context.USER_SERVICE) as UserManager
        if (!um.isUserUnlocked) {
            journal.setKv("health_state", "WAITING_FOR_UNLOCK")
            return
        }
        val req = OneTimeWorkRequestBuilder<RecoveryWorker>().build()
        WorkManager.getInstance(context).enqueueUniqueWork("smsharbor_recovery", ExistingWorkPolicy.KEEP, req)
    }
}

class RecoveryWorker(appContext: Context, params: WorkerParameters) : Worker(appContext, params) {
    override fun doWork(): Result {
        val journal = GatewayJournalDb(applicationContext)
        if (journal.getKv("desired_state") != "RUNNING") return Result.success()
        val svcIntent = Intent(applicationContext, SMSHarborGatewayService::class.java).setAction(SMSHarborGatewayService.ACTION_START)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
            applicationContext.startForegroundService(svcIntent)
        } else {
            applicationContext.startService(svcIntent)
        }
        return Result.success()
    }
}

class SmsReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (Telephony.Sms.Intents.SMS_RECEIVED_ACTION != intent.action) return
        val messages = Telephony.Sms.Intents.getMessagesFromIntent(intent)
        if (messages.isEmpty()) return
        // Inbound messages are only forwarded when owner explicitly enabled business inbound allowlist.
        val journal = GatewayJournalDb(context)
        journal.setKv("last_inbound_ms", System.currentTimeMillis().toString())
    }
}
