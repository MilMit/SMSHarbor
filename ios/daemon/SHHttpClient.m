#import "SHHttpClient.h"
#import <CommonCrypto/CommonDigest.h>
#import <CommonCrypto/CommonHMAC.h>

@implementation SHClaimedJob
@end

@implementation SHHttpClient {
    NSString *_baseUrl;
    NSString *_deviceId;
    NSString *_hmacSecret;
    NSURLSession *_session;
}

- (instancetype)initWithBaseUrl:(NSString *)baseUrl deviceId:(NSString *)deviceId hmacSecret:(NSString *)hmacSecret {
    self = [super init];
    if (self) {
        _baseUrl = [baseUrl stringByTrimmingCharactersInSet:[NSCharacterSet characterSetWithCharactersInString:@"/"]];
        _deviceId = [deviceId copy];
        _hmacSecret = [hmacSecret copy];
        NSURLSessionConfiguration *cfg = [NSURLSessionConfiguration ephemeralSessionConfiguration];
        cfg.timeoutIntervalForRequest = 12.0;
        cfg.timeoutIntervalForResource = 20.0;
        _session = [NSURLSession sessionWithConfiguration:cfg];
    }
    return self;
}

+ (NSString *)sha256Hex:(NSString *)str {
    NSData *data = [str dataUsingEncoding:NSUTF8StringEncoding];
    uint8_t digest[CC_SHA256_DIGEST_LENGTH];
    CC_SHA256(data.bytes, (CC_LONG)data.length, digest);
    NSMutableString *hex = [NSMutableString stringWithCapacity:CC_SHA256_DIGEST_LENGTH * 2];
    for (int i = 0; i < CC_SHA256_DIGEST_LENGTH; i++) {
        [hex appendFormat:@"%02x", digest[i]];
    }
    return hex;
}

+ (NSString *)hmacSha256Hex:(NSString *)canonical secret:(NSString *)secret {
    NSData *keyData = [secret dataUsingEncoding:NSUTF8StringEncoding];
    NSData *msgData = [canonical dataUsingEncoding:NSUTF8StringEncoding];
    uint8_t mac[CC_SHA256_DIGEST_LENGTH];
    CCHmac(kCCHmacAlgSHA256, keyData.bytes, keyData.length, msgData.bytes, msgData.length, mac);
    NSMutableString *hex = [NSMutableString stringWithCapacity:CC_SHA256_DIGEST_LENGTH * 2];
    for (int i = 0; i < CC_SHA256_DIGEST_LENGTH; i++) {
        [hex appendFormat:@"%02x", mac[i]];
    }
    return hex;
}

- (NSDictionary *)postSignedPath:(NSString *)path jsonBody:(NSDictionary *)dict outStatus:(NSInteger *)outStatus {
    NSData *bodyData = [NSJSONSerialization dataWithJSONObject:dict options:0 error:nil];
    NSString *bodyStr = [[NSString alloc] initWithData:bodyData encoding:NSUTF8StringEncoding] ?: @"{}";
    NSString *ts = [NSString stringWithFormat:@"%ld", (long)[[NSDate date] timeIntervalSince1970]];
    NSString *nonce = [[[NSUUID UUID] UUIDString] stringByReplacingOccurrencesOfString:@"-" withString:@""];
    NSString *bodyHash = [SHHttpClient sha256Hex:bodyStr];
    NSString *canonical = [NSString stringWithFormat:@"POST\n%@\n%@\n%@\n%@", path, ts, nonce, bodyHash];
    NSString *sig = [SHHttpClient hmacSha256Hex:canonical secret:_hmacSecret];

    NSURL *url = [NSURL URLWithString:[_baseUrl stringByAppendingString:path]];
    if (!url) {
        if (outStatus) *outStatus = 0;
        return nil;
    }
    NSMutableURLRequest *req = [NSMutableURLRequest requestWithURL:url];
    req.HTTPMethod = @"POST";
    req.HTTPBody = bodyData;
    [req setValue:@"application/json; charset=utf-8" forHTTPHeaderField:@"Content-Type"];
    [req setValue:ts forHTTPHeaderField:@"X-SMSHarbor-Timestamp"];
    [req setValue:nonce forHTTPHeaderField:@"X-SMSHarbor-Nonce"];
    [req setValue:sig forHTTPHeaderField:@"X-SMSHarbor-Signature"];

    dispatch_semaphore_t sem = dispatch_semaphore_create(0);
    __block NSData *respData = nil;
    __block NSInteger status = 0;

    NSURLSessionDataTask *task = [_session dataTaskWithRequest:req completionHandler:^(NSData *data, NSURLResponse *response, NSError *error) {
        (void)error;
        if ([response isKindOfClass:[NSHTTPURLResponse class]]) {
            status = [(NSHTTPURLResponse *)response statusCode];
        }
        respData = data;
        dispatch_semaphore_signal(sem);
    }];
    [task resume];
    dispatch_semaphore_wait(sem, dispatch_time(DISPATCH_TIME_NOW, 15 * NSEC_PER_SEC));

    if (outStatus) *outStatus = status;
    if (!respData) return nil;
    id obj = [NSJSONSerialization JSONObjectWithData:respData options:0 error:nil];
    return [obj isKindOfClass:[NSDictionary class]] ? obj : nil;
}

- (BOOL)sendHeartbeatWithHealth:(NSString *)healthState freeRamMb:(NSInteger)freeRamMb {
    return [self sendHeartbeatWithHealth:healthState freeRamMb:freeRamMb batteryPct:-1 isCharging:NO sims:@[]];
}

- (BOOL)sendHeartbeatWithHealth:(NSString *)healthState
                      freeRamMb:(NSInteger)freeRamMb
                     batteryPct:(NSInteger)batteryPct
                     isCharging:(BOOL)isCharging
                           sims:(NSArray<NSDictionary *> *)sims {
    NSInteger code = 0;
    NSString *path = [NSString stringWithFormat:@"/api/v1/devices/%@/heartbeat", _deviceId];
    NSMutableDictionary *body = [NSMutableDictionary dictionaryWithDictionary:@{
        @"health_state": healthState,
        @"service_running": @YES,
        @"free_ram_mb": @(freeRamMb),
        @"network_type": @"Wi-Fi/Cellular"
    }];
    if (batteryPct >= 0 && batteryPct <= 100) {
        body[@"battery_pct"] = @(batteryPct);
        body[@"is_charging"] = @(isCharging);
    }
    if (sims.count > 0) {
        body[@"sims"] = sims;
    }
    [self postSignedPath:path jsonBody:body outStatus:&code];
    return code >= 200 && code < 300;
}

- (NSArray<SHClaimedJob *> *)claimJobsWithLimit:(NSInteger)limit {
    NSInteger code = 0;
    NSString *path = [NSString stringWithFormat:@"/api/v1/devices/%@/jobs/claim", _deviceId];
    NSDictionary *res = [self postSignedPath:path jsonBody:@{@"limit": @(limit)} outStatus:&code];
    if (code != 200 || !res) return @[];
    NSArray *arr = res[@"jobs"];
    if (![arr isKindOfClass:[NSArray class]]) return @[];
    NSMutableArray<SHClaimedJob *> *out = [NSMutableArray array];
    for (NSDictionary *item in arr) {
        if (![item isKindOfClass:[NSDictionary class]]) continue;
        SHClaimedJob *j = [[SHClaimedJob alloc] init];
        j.jobId = [item[@"job_id"] description] ?: @"";
        j.leaseToken = [item[@"lease_token"] description] ?: @"";
        j.leaseGeneration = [item[@"lease_generation"] integerValue];
        j.recipient = [item[@"recipient"] description] ?: @"";
        j.body = [item[@"body"] description] ?: @"";
        j.simId = [item[@"sim_id"] isKindOfClass:[NSNull class]] ? nil : [item[@"sim_id"] description];
        if (j.jobId.length > 0 && j.recipient.length > 0) {
            [out addObject:j];
        }
    }
    return out;
}

- (BOOL)ackJob:(NSString *)jobId leaseToken:(NSString *)leaseToken generation:(NSInteger)generation {
    NSInteger code = 0;
    NSString *path = [NSString stringWithFormat:@"/api/v1/devices/%@/jobs/%@/ack", _deviceId, jobId];
    [self postSignedPath:path jsonBody:@{@"lease_token": leaseToken, @"lease_generation": @(generation)} outStatus:&code];
    return code == 200;
}

- (BOOL)reportMessageEvent:(NSString *)messageId state:(NSString *)state generation:(NSInteger)generation {
    return [self reportMessageEvent:messageId state:state generation:generation meta:nil];
}

- (BOOL)reportMessageEvent:(NSString *)messageId state:(NSString *)state generation:(NSInteger)generation meta:(nullable NSDictionary *)meta {
    NSInteger code = 0;
    NSString *path = [NSString stringWithFormat:@"/api/v1/devices/%@/events", _deviceId];
    NSMutableDictionary *ev = [NSMutableDictionary dictionaryWithDictionary:@{
        @"message_id": messageId,
        @"state": state,
        @"lease_generation": @(generation)
    }];
    if (meta.count > 0) {
        ev[@"meta"] = meta;
    }
    [self postSignedPath:path jsonBody:@{@"events": @[ev]} outStatus:&code];
    return code >= 200 && code < 300;
}

- (BOOL)reportInboundSender:(NSString *)sender body:(NSString *)body {
    NSInteger code = 0;
    NSString *path = [NSString stringWithFormat:@"/api/v1/devices/%@/inbound", _deviceId];
    [self postSignedPath:path jsonBody:@{@"sender": sender, @"body": body} outStatus:&code];
    return code >= 200 && code < 300;
}

@end
