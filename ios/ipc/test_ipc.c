#include "sh_ipc.h"
#include <assert.h>
#include <stdio.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <unistd.h>
#include <pthread.h>

static const char *SOCK_PATH = "/tmp/smsharbor_ipc_test.sock";
static int g_srv = -1;

static void *server_thread(void *arg) {
    (void)arg;
    char buf[64];
    int rc = sh_ipc_accept_and_verify(g_srv, getuid(), buf, sizeof(buf));
    assert(rc == 0);
    assert(strncmp(buf, "STATUS", 6) == 0);
    return NULL;
}

int main(void) {
    g_srv = sh_ipc_open_server(SOCK_PATH);
    assert(g_srv >= 0);

    pthread_t th;
    assert(pthread_create(&th, NULL, server_thread, NULL) == 0);

    int c = socket(AF_UNIX, SOCK_STREAM, 0);
    assert(c >= 0);
    struct sockaddr_un addr;
    memset(&addr, 0, sizeof(addr));
    addr.sun_family = AF_UNIX;
    snprintf(addr.sun_path, sizeof(addr.sun_path), "%s", SOCK_PATH);
    assert(connect(c, (struct sockaddr *)&addr, sizeof(addr)) == 0);
    assert(write(c, "STATUS", 6) == 6);

    char resp[128] = {0};
    ssize_t n = read(c, resp, sizeof(resp) - 1);
    assert(n > 0);
    assert(strstr(resp, "smsharbord") != NULL);
    close(c);

    pthread_join(th, NULL);
    sh_ipc_close(g_srv, SOCK_PATH);
    printf("iOS sh_ipc peer-verified Unix socket test PASS\n");
    return 0;
}
