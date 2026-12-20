#include "sh_sms_reader.h"
#include <assert.h>
#include <sqlite3.h>
#include <stdio.h>
#include <string.h>

int main(void) {
    const char *db_path = "/tmp/sh_test_sms.db";
    remove(db_path);
    sqlite3 *db = NULL;
    assert(sqlite3_open(db_path, &db) == SQLITE_OK);
    const char *ddl =
        "CREATE TABLE handle (ROWID INTEGER PRIMARY KEY, id TEXT);"
        "CREATE TABLE message (ROWID INTEGER PRIMARY KEY, handle_id INTEGER, text TEXT, service TEXT, is_from_me INTEGER, date INTEGER);"
        "INSERT INTO handle VALUES (1, '+989123456789');"
        "INSERT INTO message VALUES (1, 1, 'iMessage item', 'iMessage', 0, 1766232000);"
        "INSERT INTO message VALUES (2, 1, 'سلام پیامک', 'SMS', 0, 1766232010);";
    assert(sqlite3_exec(db, ddl, NULL, NULL, NULL) == SQLITE_OK);
    sqlite3_close(db);

    sh_sms_record_t recs[4];
    int64_t new_last = 0;
    int cnt = sh_read_new_sms(db_path, 0, recs, 4, &new_last);
    assert(cnt == 1);
    assert(recs[0].row_id == 2);
    assert(recs[0].is_sms_transport == 1);
    assert(strcmp(recs[0].peer, "+989123456789") == 0);
    assert(strcmp(recs[0].text, "سلام پیامک") == 0);
    assert(new_last == 2);
    remove(db_path);
    printf("iOS sh_sms_reader synthetic DB test PASS (1 SMS isolated from iMessage)\n");
    return 0;
}
