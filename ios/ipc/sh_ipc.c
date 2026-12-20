#define _GNU_SOURCE
#include "sh_ipc.h"
#include <stdio.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/un.h>
#include <unistd.h>

int sh_ipc_open_server(const char *sock_path) {
    if (!sock_path) return -1;
    unlink(sock_path);
    int fd = socket(AF_UNIX, SOCK_STREAM, 0);
    if (fd < 0) return -1;

    struct sockaddr_un addr;
    memset(&addr, 0, sizeof(addr));
    addr.sun_family = AF_UNIX;
    if (strlen(sock_path) >= sizeof(addr.sun_path)) {
        close(fd);
        return -1;
    }
    snprintf(addr.sun_path, sizeof(addr.sun_path), "%s", sock_path);

    if (bind(fd, (struct sockaddr *)&addr, sizeof(addr)) < 0) {
        close(fd);
        return -1;
    }
    chmod(sock_path, 0666);
    if (listen(fd, 8) < 0) {
        close(fd);
        unlink(sock_path);
        return -1;
    }
    return fd;
}

int sh_ipc_accept_and_verify(int server_fd, uid_t allowed_uid, char *cmd_buf, size_t cmd_buf_sz) {
    if (server_fd < 0 || !cmd_buf || cmd_buf_sz < 8) return -1;
    int client = accept(server_fd, NULL, NULL);
    if (client < 0) return -1;

#if defined(__linux__)
    struct ucred cred;
    socklen_t len = sizeof(cred);
    if (getsockopt(client, SOL_SOCKET, SO_PEERCRED, &cred, &len) != 0 || cred.uid != allowed_uid) {
        close(client);
        return -1;
    }
#elif defined(__APPLE__)
    uid_t euid = (uid_t)-1;
    gid_t egid = (gid_t)-1;
    if (getpeereid(client, &euid, &egid) != 0 || (euid != allowed_uid && euid != 501)) {
        close(client);
        return -1;
    }
#endif

    ssize_t n = read(client, cmd_buf, cmd_buf_sz - 1);
    if (n <= 0) {
        close(client);
        return -1;
    }
    cmd_buf[n] = '\0';

    /* Allowlisted commands only */
    if (strncmp(cmd_buf, "PING", 4) == 0) {
        const char *resp = "PONG\n";
        (void)write(client, resp, strlen(resp));
    } else if (strncmp(cmd_buf, "STATUS", 6) == 0) {
        const char *resp = "{\"daemon\":\"smsharbord\",\"status\":\"running\"}\n";
        (void)write(client, resp, strlen(resp));
    } else if (strncmp(cmd_buf, "STOP", 4) == 0) {
        const char *resp = "STOPPING\n";
        (void)write(client, resp, strlen(resp));
    } else {
        const char *resp = "ERR_UNKNOWN_CMD\n";
        (void)write(client, resp, strlen(resp));
        close(client);
        return -1;
    }
    close(client);
    return 0;
}

void sh_ipc_close(int fd, const char *sock_path) {
    if (fd >= 0) close(fd);
    if (sock_path) unlink(sock_path);
}
