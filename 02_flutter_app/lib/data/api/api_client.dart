import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'package:crypto/crypto.dart';
import 'package:amial_pay/data/api/pos_device_identity.dart';
import 'package:device_info_plus/device_info_plus.dart';
import 'package:flutter/foundation.dart';
import 'package:get/get.dart';
import 'package:get/get_connect/http/src/request/request.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:amial_pay/data/api/api_checker.dart';
import 'package:amial_pay/common/models/error_model.dart';
import 'package:amial_pay/util/app_constants.dart';
import 'package:amial_pay/data/api/idempotency_key_generator.dart';
import 'package:amial_pay/data/api/diagnostic_trace_id.dart';

class ApiClient extends GetxService {
   String appBaseUrl = AppConstants.baseUrl ;
  final SharedPreferences sharedPreferences;
  final String noInternetMessage = 'تعذّر الاتصال بالخادم. تحقق من الإنترنت ثم أعد المحاولة.';
  final int timeoutInSeconds = 30;
  BaseDeviceInfo deiceInfo;
  final String uniqueId;
  String? token;
  Map<String, String>? _mainHeaders;

  ApiClient({
    required this.appBaseUrl,
    required this.sharedPreferences,
    required this.deiceInfo,
    required this.uniqueId,

  })
  {

    _mainHeaders = {
      'Content-Type': 'application/json; charset=UTF-8',
      // AMIAL-FIX(LOGIN): بلا Accept: application/json يُرجع Laravel أخطاء 500
      // كصفحة HTML بدل JSON، فيفشل jsonDecode ويرى المستخدم «فشل تسجيل الدخول»
      // العامّة بدل السبب الحقيقي. هذا يضمن ردّاً JSON قابلاً للعرض دائماً.
      'Accept': 'application/json',
      'Authorization': 'Bearer $token',
    };

    if(uniqueId.trim().isNotEmpty || ('${deiceInfo.data['isPhysicalDevice']}' == 'true') || AppConstants.demo) {
      _mainHeaders!.addAll({
        'device-id': uniqueId,
        'os': GetPlatform.isAndroid ? 'android' : 'ios',
        'device-model': '${deiceInfo.data['brand'] ?? ''} ${deiceInfo.data['model'] ?? 'mobile'}'.trim()
      });
    }

    // **وتُعاد ترويسةُ المقعد** — فبناءُ الترويسات من جديد يُسقطها،
    // فتُرسَل مرّةً ثمّ تختفي، ويصير الجهازُ مجهولاً بعد أوّل تحديثِ رمز.
    if (_posDeviceUuid != null) {
      _mainHeaders!['X-POS-Device'] = _posDeviceUuid!;
    }
  }

   void updateHeader(String token) {
     if (_mainHeaders?['Authorization'] != 'Bearer $token') {
       _inFlightKeys.clear();
     }
     _mainHeaders = {
       'Content-Type': 'application/json; charset=UTF-8',
       'Accept': 'application/json',
       'Authorization': 'Bearer $token',
     };

     if(uniqueId.trim().isNotEmpty || ('${deiceInfo.data['isPhysicalDevice']}' == 'true') || AppConstants.demo) {
       _mainHeaders!.addAll({
         'device-id': uniqueId,
         'os': GetPlatform.isAndroid ? 'android' : 'ios',
         'device-model': '${GetPlatform.isAndroid
             ? '${deiceInfo.data['brand'] ?? ''} ${deiceInfo.data['device-model'] ?? ''}'
             : ''} ${deiceInfo.data['model'] ?? 'mobile'}'.replaceAll(' null ', ' ').trim()
       });
     }

    // **وتُعاد ترويسةُ المقعد** — فبناءُ الترويسات من جديد يُسقطها،
    // فتُرسَل مرّةً ثمّ تختفي، ويصير الجهازُ مجهولاً بعد أوّل تحديثِ رمز.
    if (_posDeviceUuid != null) {
      _mainHeaders!['X-POS-Device'] = _posDeviceUuid!;
    }
   }

   /// AMIAL-POS-DEVICES-009 — **ترويسةُ مقعد الجهاز.**
   ///
   /// ══════════════════════════════════════════════════════════════════
   /// **تُرسَل مع كلّ طلبٍ لا مع الدخول وحدَه.**
   ///
   /// فالخادمُ يقارنها بالمقعد المربوط بالرمز في كلّ طلب: رمزُ الجهاز «أ»
   /// بترويسة «ب» يُردّ. ولو أُرسلت عند الدخول فقط لكان نسخُ الرمز إلى
   /// جهازٍ آخرَ يعمل بلا أن يُكشف.
   ///
   /// **وغيابُها ليس بابَ تحرُّر**: الربطُ في الخادم، فالرمزُ يبقى على
   /// مقعده صامتاً كان حاملُه أو ناطقاً.
   ///
   /// وتُضبَط في `main` بعد الإقلاع، وتبقى عبر `updateHeader` لأنّها
   /// تُعاد من `_posDeviceUuid` المحفوظ.
   String? _posDeviceUuid;

   Future<void> attachPosDeviceHeader() async {
     final uuid = await PosDeviceIdentity.get();

     if (uuid == null || uuid.isEmpty) return;

     _posDeviceUuid = uuid;
     _mainHeaders?['X-POS-Device'] = uuid;
   }

   /// P1-BRANCHES — يحدّد الفرع النشط للـ requests القادمة.
   /// يُرسَل كـ X-Amial-Branch-ID في كل request.
   void setActiveBranchId(int? branchId) {
     if (_mainHeaders == null) return;
     if (branchId == null || branchId <= 0) {
       _mainHeaders!.remove('X-Amial-Branch-ID');
     } else {
       _mainHeaders!['X-Amial-Branch-ID'] = branchId.toString();
     }
   }



   /// AMIAL-API-QUERY-001 — **المعايير تُرسَل، لا تُستقبَل وتُرمى.**
   ///
   /// ══════════════════════════════════════════════════════════════════
   /// **العطل الذي أخفاه توقيعُ الدالّة نفسِه:**
   ///
   /// كانت تستقبل `query` ثمّ تبني `Uri.parse(appBaseUrl + uri)` **بلا
   /// أثرٍ له**. فكلُّ نداءٍ يمرّر معايير يكتب سطراً سليماً، ويُصرَّف بلا
   /// تحذير، ويصل الخادمَ **عارياً**.
   ///
   /// وثمنُه ثمانيةَ عشرَ نداءً في تسعة ملفّات:
   ///
   ///   • مسحُ باركود المنتج  ← الخادم بلا `barcode` ⇒ 422 ⇒ «تعذّر البحث»
   ///   • كلُّ فلترٍ في الشاشات ← يُضغط الزرُّ ولا تتغيّر القائمة
   ///   • ترقيمُ الصفحات       ← الصفحةُ الأولى دائماً
   ///
   /// **ولا خطأ في أيّ سجلّ**: الخادمُ يردّ ردّاً صحيحاً على سؤالٍ ناقص.
   /// وهذا أخطرُ من الانهيار — الانهيارُ يُرى، وهذا يُقرأ كأنّه صواب.
   Future<Response> getData(String uri, {Map<String, dynamic>? query, Map<String, String>? headers}) async {
    if(await ApiChecker.isVpnActive()) {
      return const Response(statusCode: -1, statusText: 'you are using vpn');
    }else{
      try {
        final full = _withQuery(appBaseUrl + uri, query);
        if (kDebugMode) debugPrint("====> GET $full");
        http.Response response = await http.get(
          Uri.parse(full),
          headers: headers ?? _mainHeaders,
        ).timeout(Duration(seconds: timeoutInSeconds));
        return handleResponse(response, uri);
      } catch (e) {
        return Response(statusCode: 1, statusText: noInternetMessage);
      }

    }
   }

   /// AMIAL-PDF-DOWNLOAD-001 — **تنزيلٌ حقيقيّ لملفٍّ محميٍّ بالمصادقة.**
   ///
   /// ══════════════════════════════════════════════════════════════════
   /// **العطل الذي وُلدت منه:**
   ///
   /// زرُّ «تنزيل إيصال PDF» كان **ينسخ نصّاً** إلى الحافظة ويقول «افتح
   /// المتصفّح». والمنسوخُ ليس رابطاً أصلاً — هو مسارُ API نسبيّ
   /// (`/api/v1/…/receipt`) بلا نطاق. ولو كان كاملاً لما نفع: **المسار
   /// خلف `Authenticate:api`**، والمتصفّحُ بلا رمزٍ فيردّ 401.
   ///
   /// فالزرُّ يَعِد بتنزيلٍ ولا يُنزّل، ويرسل صاحبَه إلى متصفّحٍ لا يملك
   /// ما يفتح به. **زرٌّ يعمل ويفعل الشيء الخطأ** — ولا خطأ في أيّ سجلّ.
   ///
   /// والتنزيلُ هنا يحمل ترويسةَ المصادقة نفسَها التي تحملها بقيّةُ
   /// النداءات، فيصل الملفُّ فعلاً.
   ///
   /// يُرجع مسارَ الملفّ على القرص، أو `null` مع سببٍ في [error].
   Future<String?> downloadFile(
     String uri, {
     required String fileName,
     Map<String, dynamic>? query,
     void Function(String reason)? onError,
   }) async {
     try {
       final full = _withQuery(appBaseUrl + uri, query);
       if (kDebugMode) debugPrint('====> DOWNLOAD $full');

       final res = await http
           .get(Uri.parse(full), headers: _mainHeaders)
           .timeout(Duration(seconds: timeoutInSeconds));

       if (res.statusCode != 200) {
         // **والسببُ يُقال بالرقم.** فرسالةٌ عامّة تُرسل صاحبَها يجرّب
         // شبكتَه بينما العطلُ في جلسته المنتهية.
         onError?.call(res.statusCode == 401 || res.statusCode == 403
             ? 'انتهت الجلسة — سجّل الدخول ثمّ أعد المحاولة'
             : 'تعذّر التنزيل من الخادم (${res.statusCode})');
         return null;
       }

       if (res.bodyBytes.isEmpty) {
         onError?.call('وصل ملفٌّ فارغ من الخادم');
         return null;
       }

       final dir = await getTemporaryDirectory();
       final path = '${dir.path}/$fileName';
       await File(path).writeAsBytes(res.bodyBytes, flush: true);

       return path;
     } catch (e) {
       onError?.call('تعذّر الاتّصال بالخادم');
       return null;
     }
   }

   /// يُلحق المعايير بالعنوان مع الحفاظ على ما فيه منها سلفاً.
   ///
   /// **والقيمُ الفارغة تُحذف** لا تُرسل فارغة: `?status=` تعني عند لارافيل
   /// «حالةٌ نصُّها فارغ» لا «كلُّ الحالات» — فتردّ قائمةً خاوية، ويظنّ
   /// المستعملُ أنّ لا بيانات. (القاعدة السابعة: «غير معروف» ليس صفراً.)
   String _withQuery(String url, Map<String, dynamic>? query) {
     if (query == null || query.isEmpty) return url;

     final base = Uri.parse(url);
     final merged = <String, String>{...base.queryParameters};

     query.forEach((k, v) {
       if (v == null) return;
       final s = v is Iterable ? v.join(',') : v.toString();
       if (s.isEmpty) return;
       merged[k] = s;
     });

     if (merged.isEmpty) return url;

     return base.replace(queryParameters: merged).toString();
   }

  /// AMIAL-PILOT-IDEM-002 — مفاتيحُ الطلبات المعلّقة.
  ///
  /// المفتاحُ حيٌّ ما دام الطلبُ بلا جواب. فإعادةُ الطلب نفسِه — بعنوانه
  /// وجسده — تحمل المفتاح نفسَه، فيراها الخادمُ إعادةً لا عمليّةً ثانية.
  final Map<String, String> _inFlightKeys = {};

  final Hmac _requestIdentityMac = Hmac(sha256,
      List<int>.generate(32, (_) => _identityRandom.nextInt(256)));
  static final Random _identityRandom = Random.secure();

  /// هويّةُ الطلب: عنوانُه وجسدُه. فطلبان مختلفا الجسد عمليّتان مختلفتان
  /// ولو تشابه عنوانُهما.
  String _autoIdentity(String uri, dynamic body) {
    String payload;
    try {
      payload = jsonEncode(body);
    } catch (_) {
      payload = body.toString();
    }
    return _requestIdentityMac.convert(utf8.encode(jsonEncode([uri, payload]))).toString();
  }

  static bool hasDefinitiveOutcome(Response response) {
    final status = response.statusCode ?? 0;
    if (status <= 1 || status >= 500 || status == 408 || status == 429) {
      return false;
    }
    if (status == 409) {
      final body = response.body;
      return body is Map && body['code'] == 'IDEMPOTENCY_FAILED_PREVIOUSLY';
    }
    return true;
  }

  Future<Response> postData(
      String uri, dynamic body, {
      Map<String, String>? headers,
      String? idempotencyKey,
      String? correlationId,
    }) async {
    if(await ApiChecker.isVpnActive()) {
      return const Response(statusCode: -1, statusText: 'you are using vpn');
    }{
      // AMIAL-SUPPORT-CORRELATION-002 — نولد المرجع قبل الشبكة لا بعدها.
      // لذلك يبقى في يد العميل حتى إن انتهى الطلب بـ timeout ولم يصل رد.
      final String traceId =
          (correlationId != null && DiagnosticTraceId.isValid(correlationId.trim()))
              ? correlationId.trim()
              : DiagnosticTraceId.generate();

      try {
        // AMIAL-SECURITY-002 (v0.7-C): debug logs آمنة
        if (kDebugMode) {
          debugPrint('====> POST $uri');
          debugPrint('====> Body keys: ${body is Map ? body.keys.toList() : "<non-map>"}');
          // لا نلوغ token أو body الكامل (قد يحتوي PIN/OTP)
        }

        // AMIAL-SECURITY-002: Idempotency-Key + Zone hint
        final requestHeaders = Map<String, String>.from(headers ?? _mainHeaders!);

        // AMIAL-PILOT-IDEM-002 — **ولا يُترك المفتاح لاجتهاد كلّ نداء.**
        //
        // قِيس: ٩٧ نداءَ `postData` بلا مفتاح مقابل ٢٦ به. ووسيطُ الخادم
        // يُولّد مفتاحاً عشوائيّاً حين لا يجد واحداً — **فالحمايةُ صفر
        // بالضبط حيث لا يتذكّرها كاتبُ النداء.**
        //
        // فصار المفتاحُ يُولَّد هنا لمن لم يُمرّره: مفتاحٌ لكلّ (عنوان +
        // جسد)، يبقى ما دام الطلبُ معلّقاً ويُتلَف حين يُجيب الخادم. ومن
        // مرّره صراحةً فمفتاحُه أولى — لأنّه يعرف حدودَ النيّة البشريّة
        // أكثرَ ممّا يعرفها هذا الموضع.
        final String autoAction = _autoIdentity(uri, body);
        final String effectiveKey = (idempotencyKey != null && idempotencyKey.isNotEmpty)
            ? idempotencyKey
            : _inFlightKeys.putIfAbsent(
                autoAction, () => IdempotencyKeyGenerator.forFinancialAction('auto'));
        requestHeaders['Idempotency-Key'] = effectiveKey;
        // الخادم يعيده في الاستجابة ويسجله مع قرارات AuditService.
        // لا يحتوي هاتفاً أو PIN أو أي PII، وهو آمن ليُقرأ للدعم.
        requestHeaders['X-Correlation-Id'] = traceId;

        requestHeaders['X-Amial-Zone'] = 'SOUTH';
        requestHeaders['X-Amial-Client-Version'] = '0.7.0';

        http.Response response0 = await http.post(
          Uri.parse(appBaseUrl+uri),
          body: jsonEncode(body),
          headers: requestHeaders,
        ).timeout(Duration(seconds: timeoutInSeconds));
        Response response = handleResponse(response0, uri);

        if (_inFlightKeys[autoAction] == effectiveKey && hasDefinitiveOutcome(response)) {
          _inFlightKeys.remove(autoAction);
        }
        return response;

      } catch (e) {
        // **ولم يصل جواب: يبقى المفتاح.** لا نعلم أوصل الطلبُ أم لا،
        // فتكون الإعادةُ إعادةً لا عمليّةً ثانية. و«لا نعلم» ليست صفراً.
        //
        // ولا نفقد خيط التشخيص: ربما وصل الطلب ونُفّذ ثم انقطع الرد.
        // لهذا لا نقول «الإنترنت ضعيف» كحقيقة، بل «تعذر تأكيد النتيجة».
        return Response(
          statusCode: 1,
          statusText: 'تعذر تأكيد نتيجة الطلب. رقم التتبع: $traceId',
          headers: {'x-correlation-id': traceId},
        );
      }

    }
  }
   Future<Response> postMultipartData(String uri, Map<String, String> body, List<MultipartBody>? multipartBody, {Map<String, String>? headers}) async {

     if(await ApiChecker.isVpnActive()) {
       return const Response(statusCode: -1, statusText: 'you are using vpn');
     }{
       try {
         // AMIAL-SECURITY-002 (v0.7-C): logs آمنة
         if (kDebugMode) {
           debugPrint('====> Multipart POST $uri (${multipartBody!.length} files)');
         }
         http.MultipartRequest request = http.MultipartRequest('POST', Uri.parse(appBaseUrl+uri));
         request.headers.addAll(headers ?? _mainHeaders!);
         for(MultipartBody multipart in multipartBody!) {
           if(multipart.file != null) {
             if(kIsWeb) {
               Uint8List list = await multipart.file!.readAsBytes();
               http.MultipartFile part = http.MultipartFile(
                 multipart.key, multipart.file!.readAsBytes().asStream(), list.length,
                 filename: multipart.file!.path,
               );
               request.files.add(part);
             }else {
               File file = File(multipart.file!.path);
               request.files.add(http.MultipartFile(
                 multipart.key, file.readAsBytes().asStream(), file.lengthSync(), filename: file.path.split('/').last,
               ));
             }
           }
         }
         request.fields.addAll(body);
         http.Response response0 = await http.Response.fromStream(await request.send());
         Response response = handleResponse(response0, uri);
         
         if (kDebugMode) debugPrint("====> Response [${response.statusCode}] $uri");
         
         return response;
       } catch (e) {
         return Response(statusCode: 1, statusText: noInternetMessage);
       }
     }

   }


   Future<Response> putData(
    String uri,
    dynamic body, {
    Map<String, dynamic>? query,
    String? contentType,
    Map<String, String>? headers,
    Function(dynamic)? decoder,
    Function(double)? uploadProgress
  }) async {
     if(await ApiChecker.isVpnActive()) {
       return const Response(statusCode: -1, statusText: 'you are using vpn');
     } {
       try {
         if (kDebugMode) debugPrint('====> PUT $uri');
         
         http.Response response0 = await http.put(
           Uri.parse(appBaseUrl+uri),
           body: jsonEncode(body),
           headers: headers ?? _mainHeaders,
         ).timeout(Duration(seconds: timeoutInSeconds));
         Response response = handleResponse(response0, uri);
         
         if (kDebugMode) debugPrint("====> Response [${response.statusCode}] $uri");
         
         return response;

       } catch (e) {
         return Response(statusCode: 1, statusText: noInternetMessage);
       }

     }

   }
   Future<Response> putMultipartData(String uri, Map<String, String> body, List<MultipartBody> multipartBody, {Map<String, String>? headers}) async {

     if(await ApiChecker.isVpnActive()) {
       return const Response(statusCode: -1, statusText: 'you are using vpn');
     } {
       try {
         if (kDebugMode) debugPrint('====> Multipart PUT $uri (${multipartBody.length} files)');
         
         http.MultipartRequest request = http.MultipartRequest('PUT', Uri.parse(appBaseUrl+uri));
         request.headers.addAll(headers ?? _mainHeaders!);
         for(MultipartBody multipart in multipartBody) {
           if(multipart.file != null) {
             if(kIsWeb) {
               Uint8List list = await multipart.file!.readAsBytes();
               http.MultipartFile part = http.MultipartFile(
                 multipart.key, multipart.file!.readAsBytes().asStream(), list.length,
                 filename: multipart.file!.path,
               );
               request.files.add(part);
             }else {
               File file = File(multipart.file!.path);
               request.files.add(http.MultipartFile(
                 multipart.key, file.readAsBytes().asStream(), file.lengthSync(), filename: file.path.split('/').last,
               ));
             }
           }
         }
         request.fields.addAll(body);
         http.Response response0 = await http.Response.fromStream(await request.send());
         Response response = handleResponse(response0, uri);
         
         if (kDebugMode) debugPrint("====> Response [${response.statusCode}] $uri");

         return response;
       } catch (e) {
         return Response(statusCode: 1, statusText: noInternetMessage);
       }
     }

   }

   Future<Response> deleteData(String uri, {Map<String, String>? headers}) async {
     if(await ApiChecker.isVpnActive()) {
       return const Response(statusCode: -1, statusText: 'you are using vpn');
     } {
       try {
         if (kDebugMode) debugPrint("====> GET $uri");
         http.Response response = await http.delete(
           Uri.parse(appBaseUrl+uri),
           headers: headers ?? _mainHeaders,
         ).timeout(Duration(seconds: timeoutInSeconds));
         return handleResponse(response, uri);
       } catch (e) {
         return Response(statusCode: 1, statusText: noInternetMessage);
       }
     }

   }

   /// طبقة دفاع أخيرة: لا تضع الواجهة نصاً تقنياً في يد التاجر حتى لو
   /// أخطأ خادم أو وكيل شبكة في إرسال رسالة غير آمنة.
   bool _containsTechnicalDetails(dynamic body) {
     final message = body is Map
         ? '${body['message'] ?? ''}'
         : '${body ?? ''}';

     return RegExp(
       r'(SQLSTATE|QueryException|PDOException|Unknown column|Connection:|insert into|select .+ from|stack trace|/var/www/|vendor/laravel)',
       caseSensitive: false,
     ).hasMatch(message);
   }

   dynamic _safeErrorBody(dynamic body, int statusCode) {
     if (statusCode < 500 && !_containsTechnicalDetails(body)) return body;

     final message = statusCode == 503
         ? 'الخدمة غير متاحة مؤقتاً. أعد المحاولة لاحقاً.'
         : 'حدثت مشكلة في الخادم. أعد المحاولة، وإذا استمرت المشكلة تواصل مع الدعم.';

     if (body is Map) {
       final safe = Map<String, dynamic>.from(body);
       safe['success'] = false;
       safe['code'] = statusCode == 503 ? 'SERVER_UNAVAILABLE' : 'SERVER_ERROR';
       safe['message'] = message;
       safe.remove('debug');
       safe.remove('exception');
       safe.remove('trace');

       return safe;
     }

     return <String, dynamic>{
       'success': false,
       'code': statusCode == 503 ? 'SERVER_UNAVAILABLE' : 'SERVER_ERROR',
       'message': message,
       'errors': <String, dynamic>{},
       'meta': <String, dynamic>{},
     };
   }

   Response handleResponse(http.Response response, String uri) {
     dynamic body;
     try {
       body = jsonDecode(response.body);
     } catch (_) {
       // الاستجابة غير JSON: لا نطبع محتواها، فقد تكون صفحة خطأ خادم.
     }

     final safeBody = _safeErrorBody(body, response.statusCode);
     final safeBodyString = safeBody is String ? safeBody : jsonEncode(safeBody);
     Response response0 = Response(
       body: safeBody,
       bodyString: safeBodyString,
       request: Request(headers: response.request!.headers, method: response.request!.method, url: response.request!.url),
       headers: response.headers,
       statusCode: response.statusCode,
       statusText: response.reasonPhrase,
     );

     if (response0.statusCode != 200 && response0.body is Map) {
       final message = '${response0.body['message'] ?? ''}';
       response0 = Response(
         body: response0.body,
         bodyString: safeBodyString,
         headers: response.headers,
         request: Request(headers: response.request!.headers, method: response.request!.method, url: response.request!.url),
         statusCode: response0.statusCode,
         statusText: message,
       );
     } else if (response0.statusCode != 200 && response0.body == null) {
       response0 = Response(statusCode: 0, statusText: noInternetMessage);
     }

     if (kDebugMode) {
       if (kDebugMode) debugPrint('====> API Response: [${response0.statusCode}] $uri');
     }

     return response0;
   }

 }
class MultipartBody {
  String key;
  File? file;

  MultipartBody(this.key, this.file);
}
