import 'dart:async';

import 'package:amial_pay/data/api/api_client.dart';
import 'package:camera/camera.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/foundation.dart' show kDebugMode, debugPrint;
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter/services.dart';
import 'package:flutter_local_notifications/flutter_local_notifications.dart';
import 'package:flutter_smart_dialog/flutter_smart_dialog.dart';
import 'package:get/get.dart';
import 'package:amial_pay/features/language/controllers/localization_controller.dart';
import 'package:amial_pay/features/setting/controllers/theme_controller.dart';
import 'package:amial_pay/helper/amial_crash_reporter.dart';
import 'package:amial_pay/helper/app_resume_state.dart';
import 'package:amial_pay/helper/notification_helper.dart';
import 'package:amial_pay/helper/route_helper.dart';
import 'package:amial_pay/theme/dark_theme.dart';
import 'package:amial_pay/theme/light_theme.dart';
import 'package:amial_pay/util/app_constants.dart';
import 'package:amial_pay/util/messages.dart';
import 'package:amial_pay/firebase_options.dart';

import 'helper/get_di.dart' as di;
import 'package:amial_pay/features/auth/controllers/session_guard.dart';

final FlutterLocalNotificationsPlugin flutterLocalNotificationsPlugin = FlutterLocalNotificationsPlugin();
List<CameraDescription> cameras = <CameraDescription>[];

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // AMIAL-SEC-LOGS-001 — `debugPrint` يطبع في نسخة الإنتاج أيضاً (يظهر في Logcat على جهاز المستخدم،
  // وفيه مسارات وأخطاء API ماليّة). في الإصدار يُجعل لا-شيء؛ يبقى كاملاً في التطوير.
  if (!kDebugMode) {
    debugPrint = (String? message, {int? wrapWidth}) {};
  }

  // AMIAL-FCM-001: كانت هنا إعدادات مشروع القالب gem-b5006 مكتوبةً يدوياً،
  // وهي لمشروع لا تملكه ولا حزمتنا مسجّلة فيه. صارت تُقرأ من AmialFirebaseOptions
  // المطابق لـ android/app/google-services.json.
  try{
    final options = AmialFirebaseOptions.forCurrentPlatform();
    await Firebase.initializeApp(options: options);
  }catch(e) {
    // منصّة غير مسجّلة أو تهيئة مكرّرة — نرجع للملف الأصلي في المشروع الأصلي.
    try {
      await Firebase.initializeApp();
    } catch (_) {
      // بلا Firebase يبقى التطبيق يعمل كاملاً عدا الإشعارات.
    }
  }

  // AMIAL-CRASH-001: أوّل ما يُهيَّأ بعد Firebase — كل ما بعده صار مرصوداً.
  await AmialCrashReporter.init();

  // تحصين الإقلاع الأول: غياب الكاميرا أو تعذّر خدمة Camera2 في بعض الأجهزة أو
  // الملفات المقيّدة لا يجوز أن يُسقط التطبيق قبل بناء أول شاشة.
  try {
    cameras = await availableCameras();
  } catch (e, s) {
    cameras = <CameraDescription>[];
    AmialCrashReporter.record(e, s, reason: 'تهيئة الكاميرا عند الإقلاع');
  }

  Map<String, Map<String, String>> languages = await di.init();

  // ══════════════════════════════════════════════════════════════════
  // AMIAL-POS-DEVICES-009 — **هويّةُ مقعد الجهاز تُلصق قبل أوّل طلب.**
  //
  // فالخادمُ يربط رمزَ الجلسة بمقعدٍ مسجَّل عند الدخول، ويقارن الترويسةَ
  // في كلّ طلبٍ بعده. **ولو أُلصقت بعد الدخول لدخل الموظّفُ بلا مقعد**
  // ثمّ تعذّر ربطُه، فيعمل في «الوضع الصامت» أبداً ولا يُغلق شيء.
  //
  // وتُلصق قبل `runApp` لا في شاشةٍ بعينها: الدخولُ له أكثرُ من باب.
  try {
    await Get.find<ApiClient>().attachPosDeviceHeader();
  } catch (_) {
    // **لا يُوقَف الإقلاعُ لأجلها** — غيابُ الترويسة يُعالَج في الخادم
    // (‏وضعٌ صامتٌ أو منعٌ صريح)، وتعطيلُ التطبيق كلِّه أسوأُ من كليهما.
  }

  // AMIAL-NOTIFY-DEEPLINK-002 — نحفظ إشعار cold-start حتى ينجح
  // تسجيل الدخول، ثم NotificationHelper يفتحه مرة واحدة إلى وجهته الصحيحة.
  // لا بيانات مالية تُفتح قبل المصادقة، ولا يُرمى الإشعار كما كان سابقاً.
  try {
    final RemoteMessage? remoteMessage =
        await FirebaseMessaging.instance.getInitialMessage();
    if (remoteMessage != null) {
      NotificationHelper.setPendingInitialNotification(
        NotificationHelper.convertNotification(remoteMessage.data),
      );
    }
    await NotificationHelper.initialize(flutterLocalNotificationsPlugin);
    FirebaseMessaging.onBackgroundMessage(myBackgroundMessageHandler);
  } catch (e, s) {
    AmialCrashReporter.record(e, s, reason: 'تهيئة الإشعارات');
  }

  // AMIAL-SESSION-GUARD-001: مراقبة دورة حياة التطبيق — إغلاق الجلسة عند
  // إطفاء الشاشة أو ضغط زرّ البيت أو نقل التطبيق إلى نافذة.
  SessionGuard.instance.attach();
  Get.find<AppResumeState>().attach();

  // ══════════════════════════════════════════════════════════════════
  // AMIAL-INSETS-001 — **شريطا النظام يُلوَّنان، وإلّا بقيا أسودين.**
  //
  // الثيمُ الأصلُ على أندرويد `Theme.Black.NoTitleBar`، فشريطُ الحالة
  // وشريطُ التنقّل أسودان. ولُوّنا في `styles.xml` — **وهذا وحدَه لا
  // يكفي**: بعضُ الأجهزة تُعيد ضبطهما بعد أوّل إطار، ولا شيءَ في
  // ٥١١ ملفَّ دارت كان ينادي `SystemChrome` مرّةً واحدة.
  //
  // **وسطوعُ الأيقونات يُقال صراحةً**: شريطُ حالةٍ أزرقُ داكنٌ يحتاج
  // أيقوناتٍ فاتحة، وشريطُ تنقّلٍ أبيضُ يحتاج داكنة. وتركُه للنظام
  // يجعل الأيقوناتِ تختفي على نصف الأجهزة — أبيضُ على أبيض.
  // ══════════════════════════════════════════════════════════════════
  // AMIAL-INSETS-002 — **الشريطان شفّافان والتطبيق يرسم تحتهما، ثم نلوّن الحشوتين بأنفسنا.**
  //
  // ما سبق (ألوان في styles.xml) لا يبلغ أندرويد 12+ أصلاً: ملفّات values-v31 تُعيد
  // تعريف `NormalTheme` بلا لونَي الشريطين، ومن أندرويد 15/16 (targetSdk 36) يُلغى
  // `windowOptOutEdgeToEdgeEnforcement` ويُفرض الرسم تحت الشريطين. فبقي الشريطان
  // أسودَين والتطبيق مقتطعاً بينهما: «فراغات من الأعلى والأسفل». الحلّ المستقلّ عن
  // إصدار النظام: وضع edge-to-edge صريح + `_SystemBarsFrame` أدناه.
  SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge);
  SystemChrome.setSystemUIOverlayStyle(const SystemUiOverlayStyle(
    statusBarColor: Colors.transparent,
    statusBarIconBrightness: Brightness.light,
    statusBarBrightness: Brightness.dark,
    systemNavigationBarColor: Colors.transparent,
    systemNavigationBarIconBrightness: Brightness.dark,
    systemNavigationBarContrastEnforced: false,
  ));

  runApp(MyApp(languages: languages));

}

class MyApp extends StatelessWidget {
  final Map<String, Map<String, String>>? languages;
  const MyApp({super.key, required this.languages});

  @override
  Widget build(BuildContext context) {
    return GetBuilder<ThemeController>(builder: (themeController) {
      return GetBuilder<LocalizationController>(builder: (localizeController) {
        // AMIAL-SPLASH-003: أُزيل SafeArea الذي كان يلفّ GetMaterialApp كلّه.
        //
        // لفّ التطبيق كاملاً بـ SafeArea خطأ بنيوي: الحشوات تُطبَّق مرّة واحدة
        // على الجذر فتُقلَّص نافذة التطبيق كلّها — كل الشاشات، لا الشاشة التي
        // تحتاجها. وهو الودجت الوحيد في هذه الشجرة القادر على تضييق عرض
        // التطبيق، وقد ظهر أثره في شاشة البداية: الشعار مقصوص من اليسار
        // والمحتوى كلّه متمركز حول 61% من عرض الشاشة لا حول منتصفها.
        //
        // الصحيح أن تستعمل كل شاشة SafeArea لنفسها — وشاشة البداية تفعل.
        return MediaQuery(
          data: MediaQuery.of(context).copyWith(textScaler: const TextScaler.linear(0.95)),
          child: GetMaterialApp(
            // AMIAL-CRASH-001: مسار الشاشات يُرفق بالعطل — «انهار عند الدفع»
            // و«انهار عند الدفع قادماً من المسح» عطلان مختلفان في التشخيص.
            navigatorObservers: [
              FlutterSmartDialog.observer,
              AmialCrashRouteObserver(),
              Get.find<AppResumeState>(),
            ],
            builder: _systemBarsBuilder(FlutterSmartDialog.init()),
            title: AppConstants.appName,
            debugShowCheckedModeBanner: false,
            navigatorKey: Get.key,
            theme: themeController.darkTheme ? dark : light,
            locale: localizeController.locale,
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            supportedLocales: AppConstants.languages.map(
              (language) => Locale(language.languageCode!, language.countryCode),
            ),
            translations: Messages(languages: languages),
            fallbackLocale: Locale(AppConstants.languages[0].languageCode!, AppConstants.languages[0].countryCode),
            initialRoute: RouteHelper.getSplashRoute(),
            getPages: RouteHelper.routes,
            defaultTransition: Transition.topLevel,
            transitionDuration: const Duration(milliseconds: 500),

          ),
        );
      },
      );
    },
    );
  }
}

/// يلفّ كلّ الشاشات: يلوّن حشوة شريط الحالة (أزرق العلامة) وحشوة شريط التنقّل
/// (سطح السمة)، ويزيل الحشوتين العلويّة والسفليّة من `MediaQuery` أسفله حتى لا
/// تُحسب مرّتين (AppBar/SafeArea). الحشوتان الجانبيّتان لا تُمسّان — انظر
/// AMIAL-SPLASH-003 أعلاه عن خطر تضييق العرض.
TransitionBuilder _systemBarsBuilder(TransitionBuilder inner) {
  return (context, child) => _SystemBarsFrame(child: inner(context, child));
}

class _SystemBarsFrame extends StatelessWidget {
  final Widget child;
  const _SystemBarsFrame({required this.child});

  @override
  Widget build(BuildContext context) {
    final mq = MediaQuery.of(context);
    final dark = Theme.of(context).brightness == Brightness.dark;
    final statusColor = dark ? const Color(0xFF1B1B1F) : const Color(0xFF053391);
    final navColor = dark ? const Color(0xFF29292D) : Colors.white;

    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: SystemUiOverlayStyle(
        statusBarColor: Colors.transparent,
        statusBarIconBrightness: Brightness.light,
        statusBarBrightness: Brightness.dark,
        systemNavigationBarColor: Colors.transparent,
        systemNavigationBarIconBrightness: dark ? Brightness.light : Brightness.dark,
        systemNavigationBarContrastEnforced: false,
      ),
      child: Column(
        children: [
          SizedBox(
            height: mq.padding.top,
            width: double.infinity,
            child: ColoredBox(color: statusColor),
          ),
          Expanded(
            child: MediaQuery.removePadding(
              context: context,
              removeTop: true,
              removeBottom: true,
              child: child,
            ),
          ),
          SizedBox(
            height: mq.padding.bottom,
            width: double.infinity,
            child: ColoredBox(color: navColor),
          ),
        ],
      ),
    );
  }
}
