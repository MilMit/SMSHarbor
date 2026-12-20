#import <UIKit/UIKit.h>

@interface SHLegacyViewController : UIViewController
- (void)handlePairingUrl:(NSURL *)url;
@end

@interface SHAppDelegate : UIResponder <UIApplicationDelegate>
@property (nonatomic, strong) UIWindow *window;
@property (nonatomic, strong) SHLegacyViewController *rootVc;
@end

@implementation SHAppDelegate
- (BOOL)application:(UIApplication *)application didFinishLaunchingWithOptions:(NSDictionary *)launchOptions {
    (void)application; (void)launchOptions;
    self.window = [[UIWindow alloc] initWithFrame:[[UIScreen mainScreen] bounds]];
    self.rootVc = [[SHLegacyViewController alloc] init];
    UINavigationController *nav = [[UINavigationController alloc] initWithRootViewController:self.rootVc];
    self.window.rootViewController = nav;
    [self.window makeKeyAndVisible];
    return YES;
}

- (BOOL)application:(UIApplication *)app openURL:(NSURL *)url options:(NSDictionary<UIApplicationOpenURLOptionsKey,id> *)options {
    (void)app; (void)options;
    if ([[url.scheme lowercaseString] isEqualToString:@"smsharbor"]) {
        [self.rootVc handlePairingUrl:url];
        return YES;
    }
    return NO;
}
@end

int main(int argc, char * argv[]) {
    @autoreleasepool {
        return UIApplicationMain(argc, argv, nil, NSStringFromClass([SHAppDelegate class]));
    }
}
