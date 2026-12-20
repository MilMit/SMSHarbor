#ifndef SH_SMS_READER_H
#define SH_SMS_READER_H

#include <stdint.h>

typedef struct {
    int64_t row_id;
    int is_from_me;
    int is_sms_transport; /* 1 only when service == 'SMS', 0 otherwise */
    int64_t date_unix;
    char peer[64];
    char text[1024];
} sh_sms_record_t;

/*
 * Opens a Messages-compatible SQLite database in strict READONLY mode.
 * Returns count of new SMS records (service = 'SMS') with ROWID > last_row_id,
 * or -1 on error. Never modifies the source database.
 */
int sh_read_new_sms(const char *db_path, int64_t last_row_id, sh_sms_record_t *out, int max_out, int64_t *new_last_row_id);
int64_t sh_get_max_rowid(const char *db_path);
/*
 * Queries the latest outbound SMS status (is_sent, is_delivered, error) for a recipient
 * since min_rowid in strict READONLY mode. Returns 1 if found, 0 if not found, -1 on error.
 */
int sh_read_outbound_status(const char *db_path, const char *peer, int64_t min_rowid, int *out_sent, int *out_delivered, int *out_error);

#endif
