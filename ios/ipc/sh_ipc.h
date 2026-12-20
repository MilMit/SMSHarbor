#ifndef SH_IPC_H
#define SH_IPC_H

#include <sys/types.h>

/*
 * Protected local Unix domain socket IPC for smsharbord.
 * Binds with mode 0600, verifies peer UID via SO_PEERCRED/getpeereid,
 * and accepts only allowlisted typed commands (PING, STATUS, STOP).
 */
int sh_ipc_open_server(const char *sock_path);
int sh_ipc_accept_and_verify(int server_fd, uid_t allowed_uid, char *cmd_buf, size_t cmd_buf_sz);
void sh_ipc_close(int fd, const char *sock_path);

#endif
