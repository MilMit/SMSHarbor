#import "SHSmsEngine.h"
#include <dlfcn.h>
#include <objc/message.h>
#include <objc/runtime.h>

@implementation SHSmsEngine

- (BOOL)isSmsTransportAvailable:(NSString **)outReason {
    static dispatch_once_t onceToken;
    dispatch_once(&onceToken, ^{
        dlopen("/System/Library/Frameworks/CoreTelephony.framework/CoreTelephony", RTLD_LAZY);
    });
    Class ctMsgCenter = NSClassFromString(@"CTMessageCenter");
    if (!ctMsgCenter) {
        if (outReason) *outReason = @"CTMessageCenter class unavailable at runtime";
        return NO;
    }
    SEL sharedSel = NSSelectorFromString(@"sharedMessageCenter");
    if (![ctMsgCenter respondsToSelector:sharedSel]) {
        if (outReason) *outReason = @"CTMessageCenter sharedMessageCenter selector missing";
        return NO;
    }
    id center = ((id (*)(id, SEL))objc_msgSend)(ctMsgCenter, sharedSel);
    SEL sendSel = NSSelectorFromString(@"sendSMSWithText:serviceCenter:toAddress:");
    if (!center || ![center respondsToSelector:sendSel]) {
        if (outReason) *outReason = @"CTMessageCenter sendSMSWithText:serviceCenter:toAddress: unavailable";
        return NO;
    }
    if (outReason) *outReason = @"CTMessageCenter SMS selector present";
    return YES;
}

- (SHSmsSendResult)sendSmsTo:(nonnull NSString *)recipient body:(nonnull NSString *)body error:(NSError **)error {
    return [self sendSmsTo:recipient body:body simId:nil error:error];
}

- (SHSmsSendResult)sendSmsTo:(nonnull NSString *)recipient body:(nonnull NSString *)body simId:(nullable NSString *)simId error:(NSError **)error {
    NSString *reason = nil;
    if (![self isSmsTransportAvailable:&reason]) {
        if (error) {
            *error = [NSError errorWithDomain:@"io.smsharbor.smsengine" code:1001 userInfo:@{NSLocalizedDescriptionKey: reason ?: @"Unsupported"}];
        }
        return SHSmsSendResultUnsupported;
    }

    Class ctMsgCenter = NSClassFromString(@"CTMessageCenter");
    SEL sharedSel = NSSelectorFromString(@"sharedMessageCenter");
    id center = ((id (*)(id, SEL))objc_msgSend)(ctMsgCenter, sharedSel);
    SEL sendCtxSel = NSSelectorFromString(@"sendSMSWithText:serviceCenterAddress:toAddress:withMoreToFollow:subscriptionContext:");
    SEL sendSel = NSSelectorFromString(@"sendSMSWithText:serviceCenter:toAddress:");

    BOOL ok = NO;
    if (simId.length > 0 && [center respondsToSelector:sendCtxSel]) {
        Class clientCls = NSClassFromString(@"CoreTelephonyClient");
        if (clientCls) {
            id client = [[clientCls alloc] init];
            SEL subSel = NSSelectorFromString(@"getSubscriptionInfoWithError:");
            if ([client respondsToSelector:subSel]) {
                NSError *subErr = nil;
                id info = ((id (*)(id, SEL, NSError **))objc_msgSend)(client, subSel, &subErr);
                SEL subsSel = NSSelectorFromString(@"subscriptionsInUse");
                if (info && [info respondsToSelector:subsSel]) {
                    NSArray *subs = ((id (*)(id, SEL))objc_msgSend)(info, subsSel);
                    NSInteger slotIdx = [simId hasPrefix:@"slot_"] ? [[simId substringFromIndex:5] integerValue] : simId.integerValue;
                    if (slotIdx >= 0 && slotIdx < (NSInteger)subs.count) {
                        id ctx = subs[slotIdx];
                        ok = ((BOOL (*)(id, SEL, NSString *, id, NSString *, BOOL, id))objc_msgSend)(center, sendCtxSel, body, nil, recipient, NO, ctx);
                        if (ok) return SHSmsSendResultSubmitted;
                    }
                }
            }
        }
    }

    ok = ((BOOL (*)(id, SEL, NSString *, id, NSString *))objc_msgSend)(center, sendSel, body, nil, recipient);
    if (!ok) {
        if (error) {
            *error = [NSError errorWithDomain:@"io.smsharbor.smsengine" code:1002 userInfo:@{NSLocalizedDescriptionKey: @"CTMessageCenter rejected or failed SMS submission"}];
        }
        return SHSmsSendResultFailed;
    }
    return SHSmsSendResultSubmitted;
}

@end
