#import <Foundation/Foundation.h>

NS_ASSUME_NONNULL_BEGIN

@interface SHClaimedJob : NSObject
@property (nonatomic, copy) NSString *jobId;
@property (nonatomic, copy) NSString *leaseToken;
@property (nonatomic, assign) NSInteger leaseGeneration;
@property (nonatomic, copy) NSString *recipient;
@property (nonatomic, copy) NSString *body;
@property (nonatomic, copy, nullable) NSString *simId;
@end

@interface SHHttpClient : NSObject
- (instancetype)initWithBaseUrl:(NSString *)baseUrl deviceId:(NSString *)deviceId hmacSecret:(NSString *)hmacSecret;
- (BOOL)sendHeartbeatWithHealth:(NSString *)healthState freeRamMb:(NSInteger)freeRamMb;
- (BOOL)sendHeartbeatWithHealth:(NSString *)healthState
                      freeRamMb:(NSInteger)freeRamMb
                     batteryPct:(NSInteger)batteryPct
                     isCharging:(BOOL)isCharging
                           sims:(NSArray<NSDictionary *> *)sims;
- (NSArray<SHClaimedJob *> *)claimJobsWithLimit:(NSInteger)limit;
- (BOOL)ackJob:(NSString *)jobId leaseToken:(NSString *)leaseToken generation:(NSInteger)generation;
- (BOOL)reportMessageEvent:(NSString *)messageId state:(NSString *)state generation:(NSInteger)generation;
- (BOOL)reportMessageEvent:(NSString *)messageId state:(NSString *)state generation:(NSInteger)generation meta:(nullable NSDictionary *)meta;
- (BOOL)reportInboundSender:(NSString *)sender body:(NSString *)body;
@end

NS_ASSUME_NONNULL_END
