#import <AVFoundation/AVFoundation.h>
#import <CoreTelephony/CTTelephonyNetworkInfo.h>
#import <CoreTelephony/CTCarrier.h>
#import <QuartzCore/QuartzCore.h>
#import <UIKit/UIKit.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <unistd.h>

@interface SHQrScannerController : UIViewController <AVCaptureMetadataOutputObjectsDelegate>
@property (nonatomic, copy) void (^onCodeScanned)(NSString *code);
@end

@implementation SHQrScannerController {
    AVCaptureSession *_session;
    AVCaptureVideoPreviewLayer *_preview;
    BOOL _handled;
}

- (void)viewDidLoad {
    [super viewDidLoad];
    self.view.backgroundColor = [UIColor blackColor];
    self.title = @"Scan Pairing QR";
    self.navigationItem.leftBarButtonItem = [[UIBarButtonItem alloc] initWithBarButtonSystemItem:UIBarButtonSystemItemCancel target:self action:@selector(onCancel)];

    _session = [[AVCaptureSession alloc] init];
    AVCaptureDevice *dev = [AVCaptureDevice defaultDeviceWithMediaType:AVMediaTypeVideo];
    if (!dev) return;
    AVCaptureDeviceInput *input = [AVCaptureDeviceInput deviceInputWithDevice:dev error:nil];
    if (!input || ![_session canAddInput:input]) return;
    [_session addInput:input];

    AVCaptureMetadataOutput *out = [[AVCaptureMetadataOutput alloc] init];
    if (![_session canAddOutput:out]) return;
    [_session addOutput:out];
    [out setMetadataObjectsDelegate:self queue:dispatch_get_main_queue()];
    out.metadataObjectTypes = @[AVMetadataObjectTypeQRCode];

    _preview = [AVCaptureVideoPreviewLayer layerWithSession:_session];
    _preview.videoGravity = AVLayerVideoGravityResizeAspectFill;
    _preview.frame = self.view.bounds;
    [self.view.layer addSublayer:_preview];
    [_session startRunning];
}

- (void)onCancel {
    [_session stopRunning];
    [self dismissViewControllerAnimated:YES completion:nil];
}

- (void)captureOutput:(AVCaptureOutput *)output didOutputMetadataObjects:(NSArray<__kindof AVMetadataObject *> *)metadataObjects fromConnection:(AVCaptureConnection *)connection {
    (void)output; (void)connection;
    if (_handled) return;
    for (AVMetadataObject *obj in metadataObjects) {
        if ([obj isKindOfClass:[AVMetadataMachineReadableCodeObject class]]) {
            NSString *val = [(AVMetadataMachineReadableCodeObject *)obj stringValue];
            if (val.length > 0) {
                _handled = YES;
                [_session stopRunning];
                [self dismissViewControllerAnimated:YES completion:^{
                    if (self.onCodeScanned) self.onCodeScanned(val);
                }];
                break;
            }
        }
    }
}
@end

@interface SHLegacyViewController : UIViewController
- (void)handlePairingUrl:(NSURL *)url;
@end

@implementation SHLegacyViewController {
    UITextField *_urlField;
    UITextField *_devIdField;
    UITextField *_secretField;
    UILabel *_statusLabel;
    UIView *_statusDot;
    UITextView *_logView;
    UIScrollView *_scroll;
}

- (void)viewDidLoad {
    [super viewDidLoad];
    self.title = @"SMSHarbor Gateway";
    self.view.backgroundColor = [UIColor colorWithRed:0.05 green:0.08 blue:0.14 alpha:1.0];

    _scroll = [[UIScrollView alloc] initWithFrame:self.view.bounds];
    _scroll.autoresizingMask = UIViewAutoresizingFlexibleWidth | UIViewAutoresizingFlexibleHeight;
    _scroll.alpha = 0.0;
    [self.view addSubview:_scroll];

    CGFloat w = self.view.bounds.size.width - 32;
    CGFloat y = 14;

    UIView *hero = [[UIView alloc] initWithFrame:CGRectMake(16, y, w, 68)];
    hero.layer.cornerRadius = 16;
    hero.clipsToBounds = YES;
    CAGradientLayer *grad = [CAGradientLayer layer];
    grad.frame = hero.bounds;
    grad.colors = @[
        (id)[UIColor colorWithRed:0.086 green:0.467 blue:0.824 alpha:1.0].CGColor,
        (id)[UIColor colorWithRed:0.059 green:0.682 blue:0.722 alpha:1.0].CGColor
    ];
    grad.startPoint = CGPointMake(0, 0);
    grad.endPoint = CGPointMake(1, 1);
    [hero.layer insertSublayer:grad atIndex:0];

    UILabel *sub = [[UILabel alloc] initWithFrame:CGRectMake(14, 10, w - 28, 48)];
    sub.text = @"SMSHarbor Gateway\nYour SIM. Your Messages. Your Control.";
    sub.numberOfLines = 2;
    sub.font = [UIFont boldSystemFontOfSize:14];
    sub.textColor = [UIColor whiteColor];
    [hero addSubview:sub];
    [_scroll addSubview:hero];
    y += 78;

    UIView *stCard = [[UIView alloc] initWithFrame:CGRectMake(16, y, w, 62)];
    stCard.backgroundColor = [UIColor colorWithRed:0.09 green:0.14 blue:0.23 alpha:1.0];
    stCard.layer.cornerRadius = 14;
    stCard.layer.borderWidth = 1.0;
    stCard.layer.borderColor = [UIColor colorWithWhite:1.0 alpha:0.08].CGColor;

    _statusDot = [[UIView alloc] initWithFrame:CGRectMake(14, 25, 12, 12)];
    _statusDot.layer.cornerRadius = 6;
    _statusDot.backgroundColor = [UIColor colorWithRed:0.96 green:0.62 blue:0.04 alpha:1.0];
    [stCard addSubview:_statusDot];

    CABasicAnimation *pulse = [CABasicAnimation animationWithKeyPath:@"transform.scale"];
    pulse.fromValue = @0.85;
    pulse.toValue = @1.25;
    pulse.duration = 1.1;
    pulse.autoreverses = YES;
    pulse.repeatCount = HUGE_VALF;
    [_statusDot.layer addAnimation:pulse forKey:@"pulse"];

    _statusLabel = [[UILabel alloc] initWithFrame:CGRectMake(34, 6, w - 48, 50)];
    _statusLabel.numberOfLines = 3;
    _statusLabel.font = [UIFont boldSystemFontOfSize:12.5];
    _statusLabel.textColor = [UIColor colorWithRed:0.40 green:0.83 blue:0.98 alpha:1.0];
    [stCard addSubview:_statusLabel];
    [_scroll addSubview:stCard];
    y += 72;

    CGFloat halfW = (w - 10) / 2.0;
    [_scroll addSubview:[self makeBtn:@"Scan QR Pair" x:16 y:y w:halfW color:[UIColor colorWithRed:0.39 green:0.40 blue:0.95 alpha:1.0] action:@selector(onScanQr)]];
    [_scroll addSubview:[self makeBtn:@"Paste Pair Link" x:16 + halfW + 10 y:y w:halfW color:[UIColor colorWithRed:0.05 green:0.65 blue:0.91 alpha:1.0] action:@selector(onPastePair)]];
    y += 50;

    [_scroll addSubview:[self makeBtn:@"Start Service" x:16 y:y w:halfW color:[UIColor colorWithRed:0.06 green:0.73 blue:0.51 alpha:1.0] action:@selector(onStart)]];
    [_scroll addSubview:[self makeBtn:@"Stop Service" x:16 + halfW + 10 y:y w:halfW color:[UIColor colorWithRed:0.94 green:0.27 blue:0.27 alpha:1.0] action:@selector(onStop)]];
    y += 50;

    [_scroll addSubview:[self makeBtn:@"Check Status" x:16 y:y w:halfW color:[UIColor colorWithRed:0.20 green:0.25 blue:0.33 alpha:1.0] action:@selector(refreshStatus)]];
    [_scroll addSubview:[self makeBtn:@"Full Log" x:16 + halfW + 10 y:y w:halfW color:[UIColor colorWithRed:0.20 green:0.25 blue:0.33 alpha:1.0] action:@selector(onViewLog)]];
    y += 52;

    _urlField = [self makeField:@"https://gateway.example.com" y:y w:w secure:NO]; y += 44;
    _devIdField = [self makeField:@"Device ID (auto-filled)" y:y w:w secure:NO]; y += 44;
    _secretField = [self makeField:@"HMAC Secret (auto-filled)" y:y w:w secure:YES]; y += 46;

    [self loadSavedConfig];

    [_scroll addSubview:[self makeBtn:@"Save Credentials" x:16 y:y w:w color:[UIColor colorWithRed:0.086 green:0.467 blue:0.824 alpha:1.0] action:@selector(onSave)]];
    y += 52;

    UILabel *logHdr = [[UILabel alloc] initWithFrame:CGRectMake(18, y, w, 20)];
    logHdr.text = @"Live Daemon Log";
    logHdr.font = [UIFont boldSystemFontOfSize:12];
    logHdr.textColor = [UIColor colorWithWhite:0.75 alpha:1.0];
    [_scroll addSubview:logHdr];
    y += 22;

    _logView = [[UITextView alloc] initWithFrame:CGRectMake(16, y, w, 150)];
    _logView.editable = NO;
    _logView.backgroundColor = [UIColor colorWithRed:0.03 green:0.05 blue:0.09 alpha:1.0];
    _logView.textColor = [UIColor colorWithRed:0.55 green:0.88 blue:0.98 alpha:1.0];
    _logView.font = [UIFont fontWithName:@"Menlo" size:10.5] ?: [UIFont systemFontOfSize:10.5];
    _logView.layer.cornerRadius = 12;
    _logView.layer.borderWidth = 1.0;
    _logView.layer.borderColor = [UIColor colorWithWhite:1.0 alpha:0.08].CGColor;
    [_scroll addSubview:_logView];
    y += 164;

    _scroll.contentSize = CGSizeMake(self.view.bounds.size.width, y);
    [self refreshStatus];
    [UIView animateWithDuration:0.35 delay:0 options:UIViewAnimationOptionCurveEaseOut animations:^{
        self->_scroll.alpha = 1.0;
    } completion:nil];
}

- (UITextField *)makeField:(NSString *)ph y:(CGFloat)y w:(CGFloat)w secure:(BOOL)sec {
    UITextField *tf = [[UITextField alloc] initWithFrame:CGRectMake(16, y, w, 40)];
    tf.placeholder = ph;
    tf.secureTextEntry = sec;
    tf.autocapitalizationType = UITextAutocapitalizationTypeNone;
    tf.autocorrectionType = UITextAutocorrectionTypeNo;
    tf.backgroundColor = [UIColor colorWithWhite:1.0 alpha:0.95];
    tf.textColor = [UIColor blackColor];
    tf.borderStyle = UITextBorderStyleRoundedRect;
    [_scroll addSubview:tf];
    return tf;
}

- (UIButton *)makeBtn:(NSString *)title x:(CGFloat)x y:(CGFloat)y w:(CGFloat)w color:(UIColor *)c action:(SEL)sel {
    UIButton *b = [UIButton buttonWithType:UIButtonTypeSystem];
    b.frame = CGRectMake(x, y, w, 40);
    b.backgroundColor = c;
    [b setTitleColor:[UIColor whiteColor] forState:UIControlStateNormal];
    b.titleLabel.font = [UIFont boldSystemFontOfSize:13.5];
    b.layer.cornerRadius = 10;
    [b setTitle:title forState:UIControlStateNormal];
    [b addTarget:self action:@selector(onBtnDown:) forControlEvents:UIControlEventTouchDown];
    [b addTarget:self action:@selector(onBtnUp:) forControlEvents:UIControlEventTouchUpInside | UIControlEventTouchUpOutside | UIControlEventTouchCancel];
    [b addTarget:self action:sel forControlEvents:UIControlEventTouchUpInside];
    return b;
}

- (void)onBtnDown:(UIButton *)b {
    [UIView animateWithDuration:0.09 animations:^{
        b.transform = CGAffineTransformMakeScale(0.96, 0.96);
    }];
}

- (void)onBtnUp:(UIButton *)b {
    [UIView animateWithDuration:0.25 delay:0 usingSpringWithDamping:0.65 initialSpringVelocity:0.6 options:0 animations:^{
        b.transform = CGAffineTransformIdentity;
    } completion:nil];
}

- (void)onScanQr {
    SHQrScannerController *scanner = [[SHQrScannerController alloc] init];
    __weak typeof(self) weakSelf = self;
    scanner.onCodeScanned = ^(NSString *code) {
        NSURL *u = [NSURL URLWithString:code];
        if (u) [weakSelf handlePairingUrl:u];
    };
    UINavigationController *nav = [[UINavigationController alloc] initWithRootViewController:scanner];
    [self presentViewController:nav animated:YES completion:nil];
}

- (void)onPastePair {
    NSString *clip = [UIPasteboard generalPasteboard].string ?: @"";
    NSURL *u = [NSURL URLWithString:[clip stringByTrimmingCharactersInSet:[NSCharacterSet whitespaceAndNewlineCharacterSet]]];
    if (!u || ![[u.scheme lowercaseString] isEqualToString:@"smsharbor"]) {
        _statusLabel.text = @"Clipboard does not contain a smsharbor://pair?... link.";
        return;
    }
    [self handlePairingUrl:u];
}

- (void)handlePairingUrl:(NSURL *)url {
    NSURLComponents *comps = [NSURLComponents componentsWithURL:url resolvingAgainstBaseURL:NO];
    NSString *serverUrl = nil;
    NSString *token = nil;
    for (NSURLQueryItem *q in comps.queryItems) {
        if ([q.name isEqualToString:@"url"]) serverUrl = q.value;
        if ([q.name isEqualToString:@"token"]) token = q.value;
    }
    if (serverUrl.length == 0 || token.length == 0) {
        _statusLabel.text = @"Invalid pairing link.";
        return;
    }
    _statusLabel.text = @"Pairing with server...";
    NSString *endpoint = [[serverUrl stringByTrimmingCharactersInSet:[NSCharacterSet characterSetWithCharactersInString:@"/"]]
                          stringByAppendingString:@"/api/v1/devices/pair"];
    NSMutableURLRequest *req = [NSMutableURLRequest requestWithURL:[NSURL URLWithString:endpoint]];
    req.HTTPMethod = @"POST";
    [req setValue:@"application/json; charset=utf-8" forHTTPHeaderField:@"Content-Type"];
    NSDictionary *payload = @{
        @"pairing_token": token,
        @"name": [[UIDevice currentDevice] name] ?: @"iPhone",
        @"platform": @"ios_jailbroken",
        @"os_version": [[UIDevice currentDevice] systemVersion] ?: @"12.5.8",
        @"app_version": @"0.9.0-pre"
    };
    req.HTTPBody = [NSJSONSerialization dataWithJSONObject:payload options:0 error:nil];

    [[[NSURLSession sharedSession] dataTaskWithRequest:req completionHandler:^(NSData *data, NSURLResponse *resp, NSError *err) {
        dispatch_async(dispatch_get_main_queue(), ^{
            NSInteger code = [(NSHTTPURLResponse *)resp statusCode];
            if (err || code != 201 || !data) {
                self->_statusLabel.text = [NSString stringWithFormat:@"Pairing failed (HTTP %ld): %@", (long)code, err.localizedDescription ?: @""];
                return;
            }
            NSDictionary *json = [NSJSONSerialization JSONObjectWithData:data options:0 error:nil];
            NSString *devId = json[@"device_id"];
            NSString *secret = json[@"hmac_secret"];
            if (devId.length > 0 && secret.length > 0) {
                self->_urlField.text = serverUrl;
                self->_devIdField.text = devId;
                self->_secretField.text = secret;
                [self onSave];
                [self onStart];
                self->_statusLabel.text = @"Paired & Background Daemon Activated!";
            } else {
                self->_statusLabel.text = @"Unexpected pairing response.";
            }
        });
    }] resume];
}

- (void)loadSavedConfig {
    NSData *d = [NSData dataWithContentsOfFile:@"/var/mobile/Library/SMSHarbor/config.json"];
    if (!d) return;
    NSDictionary *cfg = [NSJSONSerialization JSONObjectWithData:d options:0 error:nil];
    if ([cfg isKindOfClass:[NSDictionary class]]) {
        _urlField.text = cfg[@"server_url"] ?: @"";
        _devIdField.text = cfg[@"device_id"] ?: @"";
        _secretField.text = cfg[@"hmac_secret"] ?: @"";
    }
}

- (void)onSave {
    [self.view endEditing:YES];
    [[NSFileManager defaultManager] createDirectoryAtPath:@"/var/mobile/Library/SMSHarbor" withIntermediateDirectories:YES attributes:nil error:nil];
    NSDictionary *cfg = @{
        @"server_url": _urlField.text ?: @"",
        @"device_id": _devIdField.text ?: @"",
        @"hmac_secret": _secretField.text ?: @""
    };
    NSData *d = [NSJSONSerialization dataWithJSONObject:cfg options:NSJSONWritingPrettyPrinted error:nil];
    BOOL ok = [d writeToFile:@"/var/mobile/Library/SMSHarbor/config.json" atomically:YES];
    _statusLabel.text = ok ? @"Credentials saved." : @"Failed to save config.";
}

- (void)onStart {
    [@"RUNNING" writeToFile:@"/var/mobile/Library/SMSHarbor/desired_state" atomically:YES encoding:NSUTF8StringEncoding error:nil];
    _statusLabel.text = @"Desired state set to RUNNING.";
}

- (void)onStop {
    [@"STOPPED" writeToFile:@"/var/mobile/Library/SMSHarbor/desired_state" atomically:YES encoding:NSUTF8StringEncoding error:nil];
    [self sendIpcCommand:"STOP"];
    _statusLabel.text = @"Daemon stopped by owner.";
}

- (void)refreshStatus {
    NSString *resp = [self sendIpcCommand:"STATUS"];
    [UIDevice currentDevice].batteryMonitoringEnabled = YES;
    int bat = (int)([UIDevice currentDevice].batteryLevel * 100.0f);
    CTTelephonyNetworkInfo *ni = [[CTTelephonyNetworkInfo alloc] init];
    #pragma clang diagnostic push
    #pragma clang diagnostic ignored "-Wdeprecated-declarations"
    NSString *carrier = ni.subscriberCellularProvider.carrierName ?: @"No SIM";
    #pragma clang diagnostic pop
    NSString *ipcTxt = resp.length > 0 ? [@"Daemon: " stringByAppendingString:resp] : @"Daemon: Offline / Not responding";
    _statusDot.backgroundColor = resp.length > 0
        ? [UIColor colorWithRed:0.06 green:0.73 blue:0.51 alpha:1.0]
        : [UIColor colorWithRed:0.94 green:0.27 blue:0.27 alpha:1.0];
    _statusLabel.text = [NSString stringWithFormat:@"%@ | SIM: %@ | Bat: %d%%", ipcTxt, carrier, bat];
    NSString *logTxt = [NSString stringWithContentsOfFile:@"/var/log/smsharbor/daemon.log" encoding:NSUTF8StringEncoding error:nil];
    if (logTxt.length > 1400) logTxt = [logTxt substringFromIndex:logTxt.length - 1400];
    _logView.text = logTxt.length ? logTxt : @"Waiting for daemon log...";
    if (_logView.text.length > 0) {
        [_logView scrollRangeToVisible:NSMakeRange(_logView.text.length - 1, 1)];
    }
}

- (void)onViewLog {
    NSString *logTxt = [NSString stringWithContentsOfFile:@"/var/log/smsharbor/daemon.log" encoding:NSUTF8StringEncoding error:nil];
    if (logTxt.length > 2000) logTxt = [logTxt substringFromIndex:logTxt.length - 2000];
    UIAlertController *ac = [UIAlertController alertControllerWithTitle:@"smsharbord Log" message:(logTxt.length ? logTxt : @"No log entries yet.") preferredStyle:UIAlertControllerStyleAlert];
    [ac addAction:[UIAlertAction actionWithTitle:@"Close" style:UIAlertActionStyleCancel handler:nil]];
    [self presentViewController:ac animated:YES completion:nil];
}

- (NSString *)sendIpcCommand:(const char *)cmd {
    int fd = socket(AF_UNIX, SOCK_STREAM, 0);
    if (fd < 0) return @"";
    struct sockaddr_un addr;
    memset(&addr, 0, sizeof(addr));
    addr.sun_family = AF_UNIX;
    snprintf(addr.sun_path, sizeof(addr.sun_path), "/var/run/smsharbor/smsharbord.sock");
    if (connect(fd, (struct sockaddr *)&addr, sizeof(addr)) != 0) {
        close(fd);
        return @"";
    }
    (void)write(fd, cmd, strlen(cmd));
    char buf[256] = {0};
    ssize_t n = read(fd, buf, sizeof(buf) - 1);
    close(fd);
    return n > 0 ? [NSString stringWithUTF8String:buf] : @"";
}
@end
