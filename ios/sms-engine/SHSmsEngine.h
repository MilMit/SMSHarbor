#import <Foundation/Foundation.h>

typedef NS_ENUM(NSInteger, SHSmsSendResult) {
    SHSmsSendResultUnsupported = 0,
    SHSmsSendResultSubmitted = 1,
    SHSmsSendResultFailed = 2
};

@protocol SHSmsProvider <NSObject>
- (BOOL)isSmsTransportAvailable:(NSString * _Nullable * _Nullable)outReason;
- (SHSmsSendResult)sendSmsTo:(nonnull NSString *)recipient body:(nonnull NSString *)body error:(NSError * _Nullable * _Nullable)error;
- (SHSmsSendResult)sendSmsTo:(nonnull NSString *)recipient body:(nonnull NSString *)body simId:(nullable NSString *)simId error:(NSError * _Nullable * _Nullable)error;
@end

@interface SHSmsEngine : NSObject <SHSmsProvider>
@end
