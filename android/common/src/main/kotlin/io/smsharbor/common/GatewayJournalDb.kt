package io.smsharbor.common

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper

/**
 * Durable local SQLite journal for SMSHarbor Gateway.
 * Persists job acceptance BEFORE ACK, sending intent BEFORE modem invocation,
 * and per-part outcomes so multipart SMS can accurately report SENT vs PARTIALLY_SENT vs FAILED.
 */
class GatewayJournalDb(context: Context) : SQLiteOpenHelper(context, "smsharbor_journal.db", null, 2) {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("""
            CREATE TABLE IF NOT EXISTS job_journal (
                job_id TEXT PRIMARY KEY,
                lease_token TEXT NOT NULL,
                lease_generation INTEGER NOT NULL,
                recipient_e164 TEXT NOT NULL,
                body TEXT NOT NULL,
                sim_id TEXT,
                local_state TEXT NOT NULL,
                parts_total INTEGER NOT NULL DEFAULT 1,
                parts_sent INTEGER NOT NULL DEFAULT 0,
                parts_failed INTEGER NOT NULL DEFAULT 0,
                uploaded INTEGER NOT NULL DEFAULT 0,
                updated_at_ms INTEGER NOT NULL
            )
        """.trimIndent())
        db.execSQL("""
            CREATE TABLE IF NOT EXISTS job_parts (
                job_id TEXT NOT NULL,
                part_index INTEGER NOT NULL,
                sent_state TEXT NOT NULL,
                delivered INTEGER NOT NULL DEFAULT 0,
                PRIMARY KEY (job_id, part_index)
            )
        """.trimIndent())
        db.execSQL("""
            CREATE TABLE IF NOT EXISTS service_state (
                k TEXT PRIMARY KEY,
                v TEXT NOT NULL
            )
        """.trimIndent())
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {
        if (oldVersion < 2) {
            onCreate(db)
        }
    }

    fun recordAcceptedJob(jobId: String, leaseToken: String, generation: Int, recipient: String, body: String, simId: String?, partsTotal: Int) {
        val cv = ContentValues().apply {
            put("job_id", jobId)
            put("lease_token", leaseToken)
            put("lease_generation", generation)
            put("recipient_e164", recipient)
            put("body", body)
            put("sim_id", simId)
            put("local_state", "ACCEPTED_BY_DEVICE")
            put("parts_total", partsTotal)
            put("parts_sent", 0)
            put("parts_failed", 0)
            put("uploaded", 0)
            put("updated_at_ms", System.currentTimeMillis())
        }
        writableDatabase.insertWithOnConflict("job_journal", null, cv, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun updateState(jobId: String, newState: String) {
        val cv = ContentValues().apply {
            put("local_state", newState)
            put("uploaded", 0)
            put("updated_at_ms", System.currentTimeMillis())
        }
        writableDatabase.update("job_journal", cv, "job_id = ?", arrayOf(jobId))
    }

    /**
     * Records a single multipart SMS send callback and returns the aggregate state once all parts report,
     * or null if more parts are still pending.
     */
    fun recordPartSentResult(jobId: String, partIndex: Int, totalParts: Int, ok: Boolean): String? {
        val db = writableDatabase
        val partCv = ContentValues().apply {
            put("job_id", jobId)
            put("part_index", partIndex)
            put("sent_state", if (ok) "SENT" else "FAILED")
        }
        db.insertWithOnConflict("job_parts", null, partCv, SQLiteDatabase.CONFLICT_REPLACE)

        var sentCount = 0
        var failedCount = 0
        db.rawQuery("SELECT sent_state FROM job_parts WHERE job_id = ?", arrayOf(jobId)).use { c ->
            while (c.moveToNext()) {
                if (c.getString(0) == "SENT") sentCount++ else failedCount++
            }
        }
        if (sentCount + failedCount < totalParts) {
            return null
        }
        val finalState = when {
            failedCount == 0 -> "SENT"
            sentCount == 0 -> "FAILED"
            else -> "PARTIALLY_SENT"
        }
        val jCv = ContentValues().apply {
            put("parts_sent", sentCount)
            put("parts_failed", failedCount)
            put("local_state", finalState)
            put("uploaded", 0)
            put("updated_at_ms", System.currentTimeMillis())
        }
        db.update("job_journal", jCv, "job_id = ?", arrayOf(jobId))
        return finalState
    }

    fun pendingUploadEvents(): List<Triple<String, String, Int>> {
        val out = mutableListOf<Triple<String, String, Int>>()
        readableDatabase.rawQuery(
            "SELECT job_id, local_state, lease_generation FROM job_journal WHERE uploaded = 0 AND local_state IN ('SENDING','SENT','DELIVERED','PARTIALLY_SENT','FAILED')",
            null
        ).use { c ->
            while (c.moveToNext()) {
                out.add(Triple(c.getString(0), c.getString(1), c.getInt(2)))
            }
        }
        return out
    }

    fun markUploaded(jobId: String) {
        val cv = ContentValues().apply { put("uploaded", 1) }
        writableDatabase.update("job_journal", cv, "job_id = ?", arrayOf(jobId))
    }

    fun setKv(key: String, value: String) {
        val cv = ContentValues().apply {
            put("k", key)
            put("v", value)
        }
        writableDatabase.insertWithOnConflict("service_state", null, cv, SQLiteDatabase.CONFLICT_REPLACE)
    }

    fun getKv(key: String): String? {
        readableDatabase.rawQuery("SELECT v FROM service_state WHERE k = ?", arrayOf(key)).use { c ->
            return if (c.moveToFirst()) c.getString(0) else null
        }
    }
}
