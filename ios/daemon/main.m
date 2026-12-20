#import <Foundation/Foundation.h>
#import <CoreTelephony/CTTelephonyNetworkInfo.h>
#import <CoreTelephony/CTCarrier.h>
#include <dlfcn.h>
#include <mach/mach.h>
#include <pthread.h>
#include <signal.h>
#include <sys/stat.h>
#include <unistd.h>
#include "../gateway-core/sh_sms_reader.h"
#include "../ipc/sh_ipc.h"
#import "../sms-engine/SHSmsEngine.h"
#import "SHHttpClient.h"

static volatile sig_atomic_t g_should_stop = 0;
static int g_ipc_fd = -1;

static void handle_sigterm(int sig) {
    (void)sig;
    g_should_stop = 1;
}

static void *ipc_loop(void *arg) {
    (void)arg;
    char cmd[64];
    while (!g_should_stop && g_ipc_fd >= 0) {
        if (sh_ipc_accept_and_verify(g_ipc_fd, getuid(), cmd, sizeof(cmd)) == 0) {
            if (strncmp(cmd, "STOP", 4) == 0) {
                g_should_stop = 1;
                break;
            }
        }
    }
    return NULL;
}

static void read_ios_battery(NSInteger *outPct, BOOL *outCharging) {
    *outPct = -1;
    *outCharging = NO;
    void *iokit = dlopen("/System/Library/Frameworks/IOKit.framework/IOKit", RTLD_LAZY);
    if (!iokit) return;
    typedef CFMutableDictionaryRef (*fn_matching)(const char *);
    typedef unsigned int (*fn_get_svc)(unsigned int, CFDictionaryRef);
    typedef int (*fn_props)(unsigned int, CFMutableDictionaryRef *, CFAllocatorRef, unsigned int);
    typedef int (*fn_rel)(unsigned int);
    fn_matching pMatching = (fn_matching)dlsym(iokit, "IOServiceMatching");
    fn_get_svc pGetSvc = (fn_get_svc)dlsym(iokit, "IOServiceGetMatchingService");
    fn_props pProps = (fn_props)dlsym(iokit, "IORegistryEntryCreateCFProperties");
    fn_rel pRel = (fn_rel)dlsym(iokit, "IOObjectRelease");
    if (pMatching && pGetSvc && pProps && pRel) {
        unsigned int svc = pGetSvc(0, pMatching("IOPMPowerSource"));
        if (svc) {
            CFMutableDictionaryRef dict = NULL;
            if (pProps(svc, &dict, kCFAllocatorDefault, 0) == 0 && dict) {
                NSDictionary *info = (__bridge_transfer NSDictionary *)dict;
                NSNumber *cur = info[@"CurrentCapacity"];
                NSNumber *max = info[@"MaxCapacity"];
                NSNumber *ext = info[@"ExternalConnected"];
                if (cur && max && max.integerValue > 0) {
                    NSInteger pct = (cur.integerValue * 100) / max.integerValue;
                    if (pct >= 0 && pct <= 100) *outPct = pct;
                }
                if (ext) *outCharging = ext.boolValue;
            }
            pRel(svc);
        }
    }
    dlclose(iokit);
}

static NSArray<NSDictionary *> *read_ios_sims(void) {
    NSMutableArray<NSDictionary *> *out = [NSMutableArray array];
    CTTelephonyNetworkInfo *netInfo = [[CTTelephonyNetworkInfo alloc] init];
    if (@available(iOS 12.0, *)) {
        NSDictionary<NSString *, CTCarrier *> *carriers = netInfo.serviceSubscriberCellularProviders;
        NSInteger idx = 0;
        for (NSString *key in carriers) {
            CTCarrier *c = carriers[key];
            NSString *name = c.carrierName;
            if (name.length > 0) {
                [out addObject:@{
                    @"app_sim_key": [NSString stringWithFormat:@"slot_%ld", (long)idx],
                    @"slot_index": @(idx),
                    @"display_label": [NSString stringWithFormat:@"SIM %ld", (long)(idx + 1)],
                    @"carrier_name": name
                }];
                idx++;
            }
        }
    }
    if (out.count == 0) {
        #pragma clang diagnostic push
        #pragma clang diagnostic ignored "-Wdeprecated-declarations"
        CTCarrier *c = netInfo.subscriberCellularProvider;
        #pragma clang diagnostic pop
        if (c.carrierName.length > 0) {
            [out addObject:@{
                @"app_sim_key": @"slot_0",
                @"slot_index": @0,
                @"display_label": @"SIM 1",
                @"carrier_name": c.carrierName
            }];
        }
    }
    return out;
}

static void rotate_log_if_needed(const char *path, off_t maxBytes);

static void append_daemon_log(NSString *line) {
    NSString *dir = @"/var/log/smsharbor";
    [[NSFileManager defaultManager] createDirectoryAtPath:dir withIntermediateDirectories:YES attributes:nil error:nil];
    NSString *path = @"/var/log/smsharbor/daemon.log";
    rotate_log_if_needed(path.UTF8String, 262144);
    NSString *ts = [[NSISO8601DateFormatter new] stringFromDate:[NSDate date]] ?: @"";
    NSString *entry = [NSString stringWithFormat:@"[%@] %@\n", ts, line];
    NSFileHandle *fh = [NSFileHandle fileHandleForWritingAtPath:path];
    if (!fh) {
        [entry writeToFile:path atomically:YES encoding:NSUTF8StringEncoding error:nil];
    } else {
        @try {
            [fh seekToEndOfFile];
            [fh writeData:[entry dataUsingEncoding:NSUTF8StringEncoding]];
        } @catch (NSException *e) {}
        [fh closeFile];
    }
}

static void rotate_log_if_needed(const char *path, off_t maxBytes) {
    struct stat st;
    if (stat(path, &st) == 0 && st.st_size > maxBytes) {
        char bak[256];
        snprintf(bak, sizeof(bak), "%s.1", path);
        rename(path, bak);
    }
}

static NSInteger get_free_ram_mb(void) {
    vm_statistics64_data_t vm_stat;
    mach_msg_type_number_t count = HOST_VM_INFO64_COUNT;
    if (host_statistics64(mach_host_self(), HOST_VM_INFO64, (host_info64_t)&vm_stat, &count) == KERN_SUCCESS) {
        uint64_t free_bytes = (uint64_t)(vm_stat.free_count + vm_stat.inactive_count) * (uint64_t)vm_page_size;
        return (NSInteger)(free_bytes / (1024 * 1024));
    }
    return -1;
}

static NSDictionary *load_config(void) {
    NSData *data = [NSData dataWithContentsOfFile:@"/var/mobile/Library/SMSHarbor/config.json"];
    if (!data) return nil;
    id obj = [NSJSONSerialization JSONObjectWithData:data options:0 error:nil];
    return [obj isKindOfClass:[NSDictionary class]] ? obj : nil;
}

int main(int argc, const char * argv[]) {
    (void)argc; (void)argv;
    @autoreleasepool {
        signal(SIGTERM, handle_sigterm);
        signal(SIGINT, handle_sigterm);

        NSString *statePath = @"/var/mobile/Library/SMSHarbor/desired_state";
        const char *sockPath = "/var/run/smsharbor/smsharbord.sock";
        g_ipc_fd = sh_ipc_open_server(sockPath);

        pthread_t ipcThread;
        if (g_ipc_fd >= 0) {
            pthread_create(&ipcThread, NULL, ipc_loop, NULL);
        }

        SHSmsEngine *engine = [[SHSmsEngine alloc] init];
        NSString *reason = nil;
        BOOL available = [engine isSmsTransportAvailable:&reason];
        NSLog(@"[smsharbord] background daemon started. ipcFd=%d smsAvailable=%d reason=%@", g_ipc_fd, available, reason);
        append_daemon_log([NSString stringWithFormat:@"started ipcFd=%d smsAvailable=%d (%@)", g_ipc_fd, available, reason ?: @""]);

        int64_t lastRowId = 0;
        NSString *rowIdPath = @"/var/mobile/Library/SMSHarbor/last_rowid";
        NSString *savedRowId = [NSString stringWithContentsOfFile:rowIdPath encoding:NSUTF8StringEncoding error:nil];
        if (savedRowId.length > 0) {
            lastRowId = [savedRowId longLongValue];
        } else {
            lastRowId = sh_get_max_rowid("/var/mobile/Library/SMS/sms.db");
            [[NSString stringWithFormat:@"%lld", (long long)lastRowId] writeToFile:rowIdPath atomically:YES encoding:NSUTF8StringEncoding error:nil];
        }
        sh_sms_record_t records[16];
        const char *smsDbPath = "/var/mobile/Library/SMS/sms.db";
        NSMutableArray<NSMutableDictionary *> *pendingDeliveryCheck = [NSMutableArray array];

        while (!g_should_stop) {
            @autoreleasepool {
                NSString *curDesired = [[NSString stringWithContentsOfFile:statePath encoding:NSUTF8StringEncoding error:nil]
                    stringByTrimmingCharactersInSet:[NSCharacterSet whitespaceAndNewlineCharacterSet]];
                if ([curDesired isEqualToString:@"STOPPED"]) {
                    sleep(5);
                    continue;
                }

                NSDictionary *cfg = load_config();
                NSString *url = cfg[@"server_url"];
                NSString *devId = cfg[@"device_id"];
                NSString *secret = cfg[@"hmac_secret"];

                if (url.length > 0 && devId.length > 0 && secret.length > 0) {
                    SHHttpClient *http = [[SHHttpClient alloc] initWithBaseUrl:url deviceId:devId hmacSecret:secret];
                    NSInteger batPct = -1;
                    BOOL isChg = NO;
                    read_ios_battery(&batPct, &isChg);
                    NSArray<NSDictionary *> *sims = read_ios_sims();
                    BOOL hbOk = [http sendHeartbeatWithHealth:(available ? @"HEALTHY" : @"UNSUPPORTED")
                                        freeRamMb:get_free_ram_mb()
                                       batteryPct:batPct
                                       isCharging:isChg
                                             sims:sims];
                    if (!hbOk) {
                        append_daemon_log(@"heartbeat failed (check server_url / network / credentials)");
                    }

                    NSArray<SHClaimedJob *> *jobs = [http claimJobsWithLimit:3];
                    for (SHClaimedJob *job in jobs) {
                        if ([http ackJob:job.jobId leaseToken:job.leaseToken generation:job.leaseGeneration]) {
                            [http reportMessageEvent:job.jobId state:@"SENDING" generation:job.leaseGeneration];
                            NSError *sendErr = nil;
                            int64_t preRowId = sh_get_max_rowid(smsDbPath);
                            SHSmsSendResult res = [engine sendSmsTo:job.recipient body:job.body simId:job.simId error:&sendErr];
                            if (res == SHSmsSendResultSubmitted) {
                                [http reportMessageEvent:job.jobId state:@"SENT" generation:job.leaseGeneration meta:@{@"reason": @"IOS_SUBMITTED_TO_CT"}];
                                append_daemon_log([NSString stringWithFormat:@"SENT job=%@ to=%@", job.jobId, job.recipient]);
                                if (pendingDeliveryCheck.count >= 16) {
                                    [pendingDeliveryCheck removeObjectAtIndex:0];
                                }
                                [pendingDeliveryCheck addObject:[@{
                                    @"job_id": job.jobId,
                                    @"peer": job.recipient,
                                    @"gen": @(job.leaseGeneration),
                                    @"min_rowid": @(preRowId),
                                    @"ticks": @0
                                } mutableCopy]];
                            } else {
                                NSString *errMsg = sendErr.localizedDescription ?: @"CTMessageCenter failed";
                                [http reportMessageEvent:job.jobId state:@"FAILED" generation:job.leaseGeneration meta:@{@"reason": errMsg}];
                                NSLog(@"[smsharbord] send failed for %@: %@", job.jobId, errMsg);
                            }
                        }
                    }

                    NSMutableArray *toRemove = [NSMutableArray array];
                    for (NSMutableDictionary *trk in pendingDeliveryCheck) {
                        int isSent = 0, isDeliv = 0, errCode = 0;
                        int found = sh_read_outbound_status(smsDbPath, [trk[@"peer"] UTF8String], [trk[@"min_rowid"] longLongValue], &isSent, &isDeliv, &errCode);
                        if (found == 1) {
                            if (errCode != 0) {
                                [http reportMessageEvent:trk[@"job_id"] state:@"FAILED" generation:[trk[@"gen"] integerValue]
                                                    meta:@{@"reason": [NSString stringWithFormat:@"IOS_SMS_ERROR_%d", errCode]}];
                                [toRemove addObject:trk];
                            } else if (isDeliv == 1) {
                                [http reportMessageEvent:trk[@"job_id"] state:@"DELIVERED" generation:[trk[@"gen"] integerValue]
                                                    meta:@{@"reason": @"IOS_SMS_DELIVERED"}];
                                [toRemove addObject:trk];
                            }
                        }
                        NSInteger ticks = [trk[@"ticks"] integerValue] + 1;
                        trk[@"ticks"] = @(ticks);
                        if (ticks >= 24) {
                            [toRemove addObject:trk];
                        }
                    }
                    [pendingDeliveryCheck removeObjectsInArray:toRemove];
                }

                int64_t nextRowId = lastRowId;
                int count = sh_read_new_sms(smsDbPath, lastRowId, records, 16, &nextRowId);
                if (count > 0) {
                    if (lastRowId > 0 && url.length > 0 && devId.length > 0 && secret.length > 0) {
                        SHHttpClient *http = [[SHHttpClient alloc] initWithBaseUrl:url deviceId:devId hmacSecret:secret];
                        for (int i = 0; i < count; i++) {
                            if (records[i].is_from_me == 0 && records[i].is_sms_transport == 1) {
                                NSString *peer = [NSString stringWithUTF8String:records[i].peer] ?: @"";
                                NSString *txt = [NSString stringWithUTF8String:records[i].text] ?: @"";
                                if (peer.length > 0 && txt.length > 0) {
                                    [http reportInboundSender:peer body:txt];
                                }
                            }
                        }
                    }
                    lastRowId = nextRowId;
                    [[NSString stringWithFormat:@"%lld", (long long)lastRowId] writeToFile:rowIdPath atomically:YES encoding:NSUTF8StringEncoding error:nil];
                    NSLog(@"[smsharbord] observed %d new SMS rows (up to ROWID %lld)", count, (long long)lastRowId);
                }

                rotate_log_if_needed("/var/log/smsharbor/daemon.log", 1048576);
                sleep(15);
            }
        }

        sh_ipc_close(g_ipc_fd, sockPath);
        NSLog(@"[smsharbord] graceful drain complete.");
    }
    return 0;
}
