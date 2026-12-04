import 'dart:async';
import 'dart:convert';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:flutter/cupertino.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:get/get.dart';
import 'package:permission_handler/permission_handler.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:amial_pay/data/api/api_client.dart';
import 'package:amial_pay/data/api/secure_storage_helper.dart';
import 'package:amial_pay/features/auth/domain/models/user_short_data_model.dart';
import 'package:amial_pay/util/app_constants.dart';


class AuthRepo extends GetxService{
   final ApiClient apiClient;
  final SharedPreferences sharedPreferences;
  AuthRepo({required this.apiClient, required this.sharedPreferences});


  Future<Response> checkPhoneNumber({String? phoneNumber}) async {
    return apiClient.postData(AppConstants.customerPhoneCheckUri, {"phone": phoneNumber});
  }
  
  Future<Response> verifyPhoneNumber({String? phoneNumber,String? otp}) async {
    return apiClient.postData(AppConstants.customerPhoneVerifyUri, {"phone": phoneNumber, "otp": otp});
  }
   Future<Response> login({String? dialCode,String? phone, String? password}) async {
     return await apiClient.postData(
       AppConstants.customerLoginUri,
       {"phone": phone, "password": password, "dial_country_code": dialCode},
     );
   }
   Future<Response> deleteUser() async {
     return await apiClient.postData(AppConstants.customerRemove, {});
   }


   StreamSubscription<String>? _tokenRefreshSub;

   void _ensureTokenRefreshListener() {
     if (_tokenRefreshSub != null || GetPlatform.isWeb) return;
     try {
       _tokenRefreshSub = FirebaseMessaging.instance.onTokenRefresh.listen(
         (String freshToken) async {
           final trimmed = freshToken.trim();
           if (trimmed.isEmpty || !isLoggedIn()) return;
           try {
             await apiClient.postData(
               AppConstants.unifiedFcmTokenUri,
               {'token': trimmed},
             );
           } catch (_) {}
         },
         onError: (_) {},
       );
     } catch (_) {}
   }

   Future<Response> updateToken({bool? isLogOut, bool requestPermission = true}) async {
     String? deviceToken;

     if(!(isLogOut ?? false)){
       // طلب الإذن يجب أن يقع بعد تسجيل الدخول ومن سياق شاشة ظاهر، لا في
       // splash ولا بعد انتهاء الجولة التعريفية. Android 13 لا يعرض مطالبة
       // موثوقة من Firebase وحده في كل الأجهزة، لذلك نطلب POST_NOTIFICATIONS
       // صراحةً من نظام Android ثم نتحقق من FCM في iOS.
       if (requestPermission) {
         try {
           if (GetPlatform.isAndroid) {
             await Permission.notification.request();
           } else if (GetPlatform.isIOS) {
             await FirebaseMessaging.instance.requestPermission(
               alert: true, announcement: false, badge: true, carPlay: false,
               criticalAlert: false, provisional: false, sound: true,
             );
           }
         } catch (_) {}
       }

       deviceToken = await _saveDeviceToken();
       if(deviceToken != null && deviceToken.isNotEmpty && !GetPlatform.isWeb) {
         unawaited(FirebaseMessaging.instance.subscribeToTopic(AppConstants.all).catchError((_) {}));
         unawaited(FirebaseMessaging.instance.subscribeToTopic(AppConstants.users).catchError((_) {}));
         _ensureTokenRefreshListener();
       }

       // AMIAL-FCM-001: إرسال token فارغ يمسح الرمز المحفوظ على الخادم فتتوقف
       // الإشعارات نهائياً. إن تعذّر الحصول عليه نُبقي القديم كما هو.
       if(deviceToken == null || deviceToken.trim().isEmpty) {
         return Response(statusCode: 200, body: {'skipped': 'no_fcm_token'});
       }
     } else if (!GetPlatform.isWeb) {
       try {
         unawaited(FirebaseMessaging.instance.unsubscribeFromTopic(AppConstants.all).catchError((_) {}));
         unawaited(FirebaseMessaging.instance.unsubscribeFromTopic(AppConstants.users).catchError((_) {}));
       } catch (_) {}
     }

     // AMIAL-FCM-UNIFIED-001: المسار الموحّد يقبل جميع الأدوار (عميل/تاجر/POS/وكيل/مدير)
     // ويمسح الرمز إلى NULL عند الخروج بدل تخزين '@' نصّاً في قاعدة البيانات.
     return await apiClient.postData(
       AppConstants.unifiedFcmTokenUri,
       {"token": (isLogOut ?? false) ? '@' : deviceToken},
     );
   }


   /// AMIAL-FCM-001: كان `(await getToken())!` — والدالة تعيد null فعلياً حين
   /// يُرفض الإذن أو تغيب Google Play Services، فيُرمى استثناء داخل `.then()`
   /// غير المنتظَر في مسار الدخول: لا انهيار ظاهر، لكن الرمز لا يصل الخادم أبداً.
   Future<String?> _saveDeviceToken() async {
     try {
       return await FirebaseMessaging.instance.getToken();
     } catch (e) {
       debugPrint('AMIAL-FCM: تعذّر الحصول على رمز الجهاز — $e');
       return null;
     }
   }


   Future<Response>  checkOtpApi() async {
     return await apiClient.postData(AppConstants.customerCheckOtp,{});
   }

   Future<Response>  verifyOtpApi({required String otp}) async {
     return await apiClient.postData(AppConstants.customerVerifyOtp, {'otp': otp });
   }


   Future<Response> logout() async {
     return await apiClient.postData(AppConstants.customerLogoutUri,{});
   }
   Future<Response> updateProfile(Map<String,String> profileInfo, List<MultipartBody> multipartBody) async {
     return await apiClient.postMultipartData(AppConstants.customerUpdateProfile, profileInfo, multipartBody);
   }
   Future<Response>  pinVerifyApi({required String pin}) async {
     return await apiClient.postData(AppConstants.customerPinVerify,{'pin': pin});
   }

   /// AMIAL-SECURITY-002 (v0.7-C): token الآن في secure storage بدل SP.
   ///
   /// **توافق للخلف:** SecureStorageHelper يقوم migration تلقائي
   /// من SP لأول مستخدم يستخدم التطبيق بعد التحديث.
   ///
   /// **breaking change للـ controllers الموجودة:**
   /// `isLoggedIn()` و `getUserToken()` كانتا sync — الآن async.
   /// لو هناك caller يستخدمها sync، اقرأ الـ token مرة في splash وخزنه في memory.
  Future<bool> saveUserToken(String token) async {
    // يبقى الرمز في الذاكرة كذلك. من دونه تعمل الترويسة في لحظة الدخول
    // فقط، لكن SessionGuard يقرأ cache فارغاً بعد ذلك ويعامل الجلسة كأنها
    // غير موجودة. والأخطر عند إعادة تشغيل التطبيق: لا تُعاد الترويسة من
    // secure storage فترد خدمات التاجر 401 مع أن المستخدم دخل فعلاً.
    _cachedToken = token;
    apiClient.token = token;
    apiClient.updateHeader(token);
    await SecureStorageHelper.instance.setToken(token);
    return true;
  }

   /// Sync wrapper للـ token (للـ controllers التي تتوقع sync).
   /// **مهم:** يجب استدعاء [primeTokenCache] في splash قبل استخدامه.
   String? _cachedToken;
   String _cachedProfile = '';

   /// يجب استدعاؤه في bootstrap (splash).
   Future<void> primeTokenCache() async {
     _cachedToken = await SecureStorageHelper.instance.getToken();
     _cachedProfile = await SecureStorageHelper.instance.migratePreference(AppConstants.userData, sharedPreferences) ?? '';
     if (_cachedToken != null) {
       apiClient.token = _cachedToken;
       apiClient.updateHeader(_cachedToken!);
     }
   }

   String? getUserToken() {
     // يعود null لو لم يُستدعَ primeTokenCache بعد
     return _cachedToken;
   }

   /// Async version — يتجاوز الـ cache ويقرأ من الـ disk.
   Future<String?> getUserTokenAsync() async {
     final token = await SecureStorageHelper.instance.getToken();
     _cachedToken = token;
     return token;
   }

   bool isLoggedIn() {
     return _cachedToken != null && _cachedToken!.isNotEmpty;
   }

  Future<void> removeUserToken() async {
    _cachedToken = null;
    apiClient.token = null;
    // لا نُبقي Authorization قديمة بعد الخروج؛ الرمز المحذوف لا يجوز أن
    // يرافق أي طلب جديد في الذاكرة.
    apiClient.updateHeader('');
    await SecureStorageHelper.instance.removeToken();
  }

   void removeCustomerToken() async {
     removeUserToken();
   }

   // for Forget password
   Future<Response> forgetPassOtp({String? phoneNumber}) async {
     return apiClient.postData(AppConstants.customerForgetPassOtpUri, {"phone": phoneNumber});
   }
   Future<Response> forgetPassVerification({String? phoneNumber, String? otp}) async {
     return apiClient.postData(AppConstants.customerForgetPassVerification, {"phone": phoneNumber, "otp": otp});
   }


   Future<void> setBiometric(bool isActive) async {
    if(!isActive) {
     await deleteSecureData(AppConstants.biometricPin);
    }
     sharedPreferences.setBool(AppConstants.biometricAuth, isActive);
   }

   bool isBiometricEnabled() {
     return sharedPreferences.getBool(AppConstants.biometricAuth) ?? false;
   }

   final FlutterSecureStorage _storage = const FlutterSecureStorage();

   IOSOptions _getIOSOptions() => const IOSOptions(
     accessibility: KeychainAccessibility.first_unlock,
   );

   AndroidOptions _getAndroidOptions() => const AndroidOptions(encryptedSharedPreferences: true);

   Future<String> readSecureData(String key) async {
     String value = "";
     try {
      String value0 = await (_storage.read(key: key, aOptions: _getAndroidOptions(), iOptions: _getIOSOptions())) ?? "";
       String decodeValue =  utf8.decode(base64Url.decode(value0));
       value = decodeValue.replaceRange(4, decodeValue.length, '');

     } catch (e) {
       debugPrint('error ===> $e');

     }
     return value;
   }

   Future<void> deleteSecureData(String key) async {
     try {
       await _storage.delete(key: key, iOptions: _getIOSOptions(), aOptions: _getAndroidOptions());
     } catch (e) {
       debugPrint('error ===> $e');
     }

   }

   Future<void> writeSecureData(String key, String? value) async {
     String uniqueKey = base64Encode(utf8.encode('${UniqueKey().toString()}${UniqueKey().toString()}'));
     String storeValue = base64Encode(utf8.encode('$value $uniqueKey'));
     try {
       await _storage.write(
         key: key,
         value: storeValue,
         iOptions: _getIOSOptions(),
         aOptions: _getAndroidOptions(),
       );
     } catch (e) {
       debugPrint('error from : repo : $e');
     }
   }

   Future<bool> containsKeyInSecureData(String key) async {
     var containsKey = await _storage.containsKey(key: key, aOptions: _getAndroidOptions(), iOptions: _getIOSOptions());
     return containsKey;
   }

   Future<void> setUserData(UserShortDataModel userData) async {
     final value = jsonEncode(userData.toJson());
     await SecureStorageHelper.instance.setSecure(AppConstants.userData, value);
     _cachedProfile = value;
   }

   Future<void> removeUserData() async {
     _cachedProfile = '';
     await sharedPreferences.remove(AppConstants.userData);
     await SecureStorageHelper.instance.removeSecure(AppConstants.userData);
   }

   String getUserData() => _cachedProfile;

   Future<void> setTourWidgetStatus(bool newValue) async {
     sharedPreferences.setBool(AppConstants.showTourWidget, newValue);
   }

   bool showTourWidget() {
     return sharedPreferences.getBool(AppConstants.showTourWidget) ?? true;
   }

   Future<void> setWelcomeBottomSheetStatus(bool newValue) async {
     sharedPreferences.setBool(AppConstants.showWelcomeBottomSheet, newValue);
   }

   bool showWelcomeBottomSheet() {
     return sharedPreferences.getBool(AppConstants.showWelcomeBottomSheet) ?? true;
   }

}
