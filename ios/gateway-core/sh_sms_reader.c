#include "sh_sms_reader.h"
#include <sqlite3.h>
#include <string.h>
#include <stdio.h>

int sh_read_new_sms(const char *db_path, int64_t last_row_id, sh_sms_record_t *out, int max_out, int64_t *new_last_row_id) {
    if (!db_path || !out || max_out <= 0 || !new_last_row_id) return -1;
    *new_last_row_id = last_row_id;

    sqlite3 *db = NULL;
    int rc = sqlite3_open_v2(db_path, &db, SQLITE_OPEN_READONLY, NULL);
    if (rc != SQLITE_OK) {
        if (db) sqlite3_close(db);
        return -1;
    }

    const char *sql =
        "SELECT m.ROWID, m.is_from_me, m.service, m.date, IFNULL(h.id, ''), IFNULL(m.text, '') "
        "FROM message m "
        "LEFT JOIN handle h ON h.ROWID = m.handle_id "
        "WHERE m.ROWID > ? AND m.service = 'SMS' "
        "ORDER BY m.ROWID ASC LIMIT ?";

    sqlite3_stmt *stmt = NULL;
    rc = sqlite3_prepare_v2(db, sql, -1, &stmt, NULL);
    if (rc != SQLITE_OK) {
        sqlite3_close(db);
        return -1;
    }

    sqlite3_bind_int64(stmt, 1, last_row_id);
    sqlite3_bind_int(stmt, 2, max_out);

    int count = 0;
    while ((rc = sqlite3_step(stmt)) == SQLITE_ROW && count < max_out) {
        sh_sms_record_t *rec = &out[count];
        memset(rec, 0, sizeof(*rec));
        rec->row_id = sqlite3_column_int64(stmt, 0);
        rec->is_from_me = sqlite3_column_int(stmt, 1);
        const char *svc = (const char *)sqlite3_column_text(stmt, 2);
        rec->is_sms_transport = (svc && strcmp(svc, "SMS") == 0) ? 1 : 0;
        rec->date_unix = sqlite3_column_int64(stmt, 3);
        const char *peer = (const char *)sqlite3_column_text(stmt, 4);
        const char *txt = (const char *)sqlite3_column_text(stmt, 5);
        if (peer) snprintf(rec->peer, sizeof(rec->peer), "%s", peer);
        if (txt) snprintf(rec->text, sizeof(rec->text), "%s", txt);
        if (rec->row_id > *new_last_row_id) {
            *new_last_row_id = rec->row_id;
        }
        count++;
    }

    sqlite3_finalize(stmt);
    sqlite3_close(db);
    return count;
}

int64_t sh_get_max_rowid(const char *db_path) {
    if (!db_path) return 0;
    sqlite3 *db = NULL;
    if (sqlite3_open_v2(db_path, &db, SQLITE_OPEN_READONLY, NULL) != SQLITE_OK) {
        if (db) sqlite3_close(db);
        return 0;
    }
    sqlite3_stmt *stmt = NULL;
    int64_t max_id = 0;
    if (sqlite3_prepare_v2(db, "SELECT IFNULL(MAX(ROWID), 0) FROM message", -1, &stmt, NULL) == SQLITE_OK) {
        if (sqlite3_step(stmt) == SQLITE_ROW) {
            max_id = sqlite3_column_int64(stmt, 0);
        }
        sqlite3_finalize(stmt);
    }
    sqlite3_close(db);
    return max_id;
}

int sh_read_outbound_status(const char *db_path, const char *peer, int64_t min_rowid, int *out_sent, int *out_delivered, int *out_error) {
    if (!db_path || !peer) return -1;
    sqlite3 *db = NULL;
    if (sqlite3_open_v2(db_path, &db, SQLITE_OPEN_READONLY, NULL) != SQLITE_OK) {
        if (db) sqlite3_close(db);
        return -1;
    }
    const char *sql =
        "SELECT IFNULL(m.is_sent, 0), IFNULL(m.is_delivered, 0), IFNULL(m.error, 0) "
        "FROM message m "
        "LEFT JOIN handle h ON h.ROWID = m.handle_id "
        "WHERE m.ROWID > ? AND m.is_from_me = 1 AND m.service = 'SMS' AND h.id = ? "
        "ORDER BY m.ROWID DESC LIMIT 1";
    sqlite3_stmt *stmt = NULL;
    if (sqlite3_prepare_v2(db, sql, -1, &stmt, NULL) != SQLITE_OK) {
        sqlite3_close(db);
        return -1;
    }
    sqlite3_bind_int64(stmt, 1, min_rowid);
    sqlite3_bind_text(stmt, 2, peer, -1, SQLITE_TRANSIENT);
    int found = 0;
    if (sqlite3_step(stmt) == SQLITE_ROW) {
        if (out_sent) *out_sent = sqlite3_column_int(stmt, 0);
        if (out_delivered) *out_delivered = sqlite3_column_int(stmt, 1);
        if (out_error) *out_error = sqlite3_column_int(stmt, 2);
        found = 1;
    }
    sqlite3_finalize(stmt);
    sqlite3_close(db);
    return found;
}
