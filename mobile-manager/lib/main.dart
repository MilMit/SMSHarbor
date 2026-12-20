import 'package:flutter/material.dart';
import 'services/api_client.dart';

void main() {
  runApp(const SMSHarborManagerApp());
}

class SMSHarborManagerApp extends StatefulWidget {
  const SMSHarborManagerApp({super.key});

  @override
  State<SMSHarborManagerApp> createState() => _SMSHarborManagerAppState();
}

class _SMSHarborManagerAppState extends State<SMSHarborManagerApp> {
  Locale _locale = const Locale('en');
  ThemeMode _themeMode = ThemeMode.dark;
  int _tab = 0;

  final List<ServerProfile> _profiles = [
    const ServerProfile(name: 'Self-Hosted HTTPS', baseUrl: 'https://gateway.example.invalid', apiKey: ''),
    const ServerProfile(name: 'Local LAN (mDNS)', baseUrl: 'https://192.168.1.50:8443', apiKey: '', isLocalLan: true),
  ];
  int _activeProfileIdx = 0;

  @override
  Widget build(BuildContext context) {
    final isFa = _locale.languageCode == 'fa';
    final profile = _profiles[_activeProfileIdx];
    final tabs = [
      _DashboardTab(isFa: isFa, profile: profile),
      _ComposeTab(isFa: isFa, profile: profile),
      _DevicesTab(isFa: isFa, profile: profile),
      _ConnectionWizardTab(
        isFa: isFa,
        profile: profile,
        onSave: (p) => setState(() => _profiles[_activeProfileIdx] = p),
      ),
    ];

    return MaterialApp(
      title: 'SMSHarbor Manager',
      locale: _locale,
      theme: ThemeData(colorSchemeSeed: Colors.lightBlue, useMaterial3: true, brightness: Brightness.light),
      darkTheme: ThemeData(colorSchemeSeed: Colors.lightBlue, useMaterial3: true, brightness: Brightness.dark),
      themeMode: _themeMode,
      home: Directionality(
        textDirection: isFa ? TextDirection.rtl : TextDirection.ltr,
        child: LayoutBuilder(
          builder: (context, constraints) {
            final isWide = constraints.maxWidth >= 720;
            return Scaffold(
              appBar: AppBar(
                title: Text(isFa ? 'مدیریت SMSHarbor' : 'SMSHarbor Manager'),
                actions: [
                  DropdownButton<int>(
                    value: _activeProfileIdx,
                    underline: const SizedBox.shrink(),
                    items: List.generate(_profiles.length, (i) => DropdownMenuItem(value: i, child: Text(_profiles[i].name))),
                    onChanged: (v) {
                      if (v != null) setState(() => _activeProfileIdx = v);
                    },
                  ),
                  IconButton(
                    icon: const Icon(Icons.language),
                    onPressed: () => setState(() => _locale = isFa ? const Locale('en') : const Locale('fa')),
                  ),
                  IconButton(
                    icon: const Icon(Icons.brightness_6),
                    onPressed: () => setState(() => _themeMode = _themeMode == ThemeMode.dark ? ThemeMode.light : ThemeMode.dark),
                  ),
                ],
              ),
              body: Row(
                children: [
                  if (isWide)
                    NavigationRail(
                      selectedIndex: _tab,
                      onDestinationSelected: (i) => setState(() => _tab = i),
                      labelType: NavigationRailLabelType.all,
                      destinations: [
                        NavigationRailDestination(icon: const Icon(Icons.dashboard), label: Text(isFa ? 'داشبورد' : 'Dashboard')),
                        NavigationRailDestination(icon: const Icon(Icons.send), label: Text(isFa ? 'ارسال' : 'Compose')),
                        NavigationRailDestination(icon: const Icon(Icons.devices), label: Text(isFa ? 'دستگاه‌ها' : 'Devices')),
                        NavigationRailDestination(icon: const Icon(Icons.settings_ethernet), label: Text(isFa ? 'اتصال' : 'Connect')),
                      ],
                    ),
                  Expanded(child: tabs[_tab]),
                ],
              ),
              bottomNavigationBar: isWide
                  ? null
                  : NavigationBar(
                      selectedIndex: _tab,
                      onDestinationSelected: (i) => setState(() => _tab = i),
                      destinations: [
                        NavigationDestination(icon: const Icon(Icons.dashboard), label: isFa ? 'داشبورد' : 'Dashboard'),
                        NavigationDestination(icon: const Icon(Icons.send), label: isFa ? 'ارسال' : 'Compose'),
                        NavigationDestination(icon: const Icon(Icons.devices), label: isFa ? 'دستگاه‌ها' : 'Devices'),
                        NavigationDestination(icon: const Icon(Icons.settings_ethernet), label: isFa ? 'اتصال' : 'Connect'),
                      ],
                    ),
            );
          },
        ),
      ),
    );
  }
}

class _DashboardTab extends StatelessWidget {
  final bool isFa;
  final ServerProfile profile;
  const _DashboardTab({required this.isFa, required this.profile});

  @override
  Widget build(BuildContext context) {
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Card(
          child: ListTile(
            leading: Icon(profile.isLocalLan ? Icons.lan : Icons.cloud_done),
            title: Text(isFa ? 'پروفایل فعال: ${profile.name}' : 'Active Profile: ${profile.name}'),
            subtitle: Text(profile.baseUrl),
          ),
        ),
        Card(
          child: ListTile(
            title: Text(isFa ? 'حالت مدیر استاندارد iOS / دسکتاپ' : 'Manager Mode Notice'),
            subtitle: Text(isFa
                ? 'آیفون غیرجیلبریک فقط مدیر است و ارسال خودکار پس‌زمینه ندارد.'
                : 'Standard non-jailbroken iOS & Desktop operate in Manager-only mode.'),
          ),
        ),
      ],
    );
  }
}

class _ComposeTab extends StatefulWidget {
  final bool isFa;
  final ServerProfile profile;
  const _ComposeTab({required this.isFa, required this.profile});

  @override
  State<_ComposeTab> createState() => _ComposeTabState();
}

class _ComposeTabState extends State<_ComposeTab> {
  final _toCtrl = TextEditingController();
  final _bodyCtrl = TextEditingController();
  String _status = '';
  int _segments = 1;
  String _encoding = 'GSM-7';

  void _recalc(String text) {
    final isGsm = RegExp(r'^[\x20-\x7E\r\n]*$').hasMatch(text);
    final len = text.length;
    setState(() {
      _encoding = isGsm ? 'GSM-7' : 'UCS-2';
      _segments = isGsm ? (len <= 160 ? 1 : (len / 153).ceil()) : (len <= 70 ? 1 : (len / 67).ceil());
    });
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          TextField(controller: _toCtrl, decoration: InputDecoration(labelText: widget.isFa ? 'شماره گیرنده (+98...)' : 'Recipient (+98...)')),
          const SizedBox(height: 12),
          TextField(
            controller: _bodyCtrl,
            maxLines: 4,
            onChanged: _recalc,
            decoration: InputDecoration(labelText: widget.isFa ? 'متن پیامک' : 'Message Text'),
          ),
          const SizedBox(height: 8),
          Text('$_encoding · ${_bodyCtrl.text.length} chars · $_segments segment(s)', style: Theme.of(context).textTheme.bodySmall),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: () async {
              if (widget.profile.apiKey.isEmpty) {
                setState(() => _status = widget.isFa ? 'ابتدا در بخش اتصال کلید API را وارد کنید.' : 'Configure API key in Connect tab first.');
                return;
              }
              final client = SMSHarborApiClient(widget.profile);
              final res = await client.sendSms(
                recipient: _toCtrl.text.trim(),
                body: _bodyCtrl.text,
                idempotencyKey: 'fl_${DateTime.now().millisecondsSinceEpoch}',
              );
              setState(() => _status = res.toString());
            },
            child: Text(widget.isFa ? 'ثبت در صف ارسال (202)' : 'Queue SMS (202)'),
          ),
          if (_status.isNotEmpty) Padding(padding: const EdgeInsets.only(top: 12), child: Text(_status)),
        ],
      ),
    );
  }
}

class _DevicesTab extends StatelessWidget {
  final bool isFa;
  final ServerProfile profile;
  const _DevicesTab({required this.isFa, required this.profile});

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Text(isFa ? 'لیست دروازه‌های اندروید و آیفون جیلبریک‌شده' : 'Paired Android & Jailbroken iOS Gateways'),
    );
  }
}

class _ConnectionWizardTab extends StatefulWidget {
  final bool isFa;
  final ServerProfile profile;
  final ValueChanged<ServerProfile> onSave;
  const _ConnectionWizardTab({required this.isFa, required this.profile, required this.onSave});

  @override
  State<_ConnectionWizardTab> createState() => _ConnectionWizardTabState();
}

class _ConnectionWizardTabState extends State<_ConnectionWizardTab> {
  late final TextEditingController _urlCtrl = TextEditingController(text: widget.profile.baseUrl);
  late final TextEditingController _keyCtrl = TextEditingController(text: widget.profile.apiKey);

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        children: [
          TextField(controller: _urlCtrl, decoration: InputDecoration(labelText: widget.isFa ? 'آدرس سرور HTTPS' : 'HTTPS Server URL')),
          const SizedBox(height: 12),
          TextField(controller: _keyCtrl, obscureText: true, decoration: InputDecoration(labelText: widget.isFa ? 'کلید API' : 'API Key')),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: () => widget.onSave(ServerProfile(
              name: widget.profile.name,
              baseUrl: _urlCtrl.text.trim(),
              apiKey: _keyCtrl.text.trim(),
              isLocalLan: widget.profile.isLocalLan,
            )),
            child: Text(widget.isFa ? 'ذخیره پروفایل' : 'Save Profile'),
          ),
        ],
      ),
    );
  }
}
