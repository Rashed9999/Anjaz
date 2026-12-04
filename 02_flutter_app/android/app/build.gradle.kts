import java.util.Properties
import java.io.FileInputStream

plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
    id("dev.flutter.flutter-gradle-plugin")
    // AMIAL-FCM-001: بدون تطبيق هذه الإضافة لا يُقرأ google-services.json إطلاقاً،
    // فلا يُولَّد values.xml ولا تُسجَّل الحزمة لدى Firebase — الإشعارات تصمت بلا خطأ.
    // كانت معرَّفة في settings.gradle.kts بـ `apply false` ولم تُطبَّق هنا قطّ.
    id("com.google.gms.google-services")
    // AMIAL-CRASH-001: تُطبَّق بعد google-services — تقرأ منها معرّف المشروع.
    id("com.google.firebase.crashlytics")
}

val keystoreProperties = Properties()
val keystorePropertiesFile = rootProject.file("key.properties")
if (keystorePropertiesFile.exists()) {
    keystoreProperties.load(FileInputStream(keystorePropertiesFile))
}

android {
    // AMIAL-BRANDING-001
    namespace = "amialpay.com"
    compileSdk = flutter.compileSdkVersion
    // AMIAL-ANDROID-NDK-001 — `jni` و`integration_test` يطلبان هذا الحد.
    // تثبيته يمنع اعتماد البناء على NDK الافتراضي المتحرك في Flutter.
    ndkVersion = "28.2.13676358"

    defaultConfig {
        applicationId = "amialpay.com"
        minSdk = 21  // AMIAL-BRANDING-001: ثابت 21 لـ secure storage + adaptive icons
        targetSdk = maxOf(36, flutter.targetSdkVersion)
        versionCode = flutter.versionCode
        versionName = flutter.versionName
        multiDexEnabled = true
    }

    compileOptions {
        isCoreLibraryDesugaringEnabled = true
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }

    // ══════════════════════════════════════════════════════════════════
    //  `kotlinOptions` مهجورةٌ لا محذوفة — **قِيس ولم يُفترَض.**
    //
    //  قالبُ Flutter الحاليُّ نفسُه هجرها إلى `compilerOptions`، فيبدو
    //  للناظر أنّها أُزيلت مع Kotlin 2.2. وفُحصت جرّةُ الإضافة:
    //  `kotlin-gradle-plugin-2.2.20.jar` فيها `DeprecatedKotlinJvmOptions`
    //  و`KotlinJvmOptionsCompat` — **فهي تعمل**.
    //
    //  فلم تُغيَّر: تغييرٌ ثانٍ في هجرةٍ لا يمكن اختبارُها في هذه الحاوية
    //  (لا مُصرِّفَ أندرويد فيها) مخاطرةٌ بلا سبب. ويُهاجَر حين تُزال فعلاً،
    //  ومعه `jvmTarget` إلى `JvmTarget.JVM_11` بالصيغة الجديدة.
    // ══════════════════════════════════════════════════════════════════
    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_11.toString()
    }


    signingConfigs {
        create("release") {
            keyAlias = keystoreProperties["keyAlias"] as String?
            keyPassword = keystoreProperties["keyPassword"] as String?
            storeFile = keystoreProperties["storeFile"]?.let { rootProject.file(it as String) }
            storePassword = keystoreProperties["storePassword"] as String?
        }
    }

    buildTypes {
        getByName("release") {
            // AMIAL-APK-SIGNING-002 — release يجب أن يحمل هوية توقيع ثابتة.
            // GitHub runners مؤقتة؛ debug.keystore يتغيّر من بناءٍ لآخر،
            // فيرفض Android التحديث لأن الناشر يبدو مختلفاً.
            signingConfig = signingConfigs.getByName("release")

            // AMIAL-SEC-OBFUSCATE-001 — R8: تصغيرٌ وتعتيمٌ للشيفرة الأصلية وإزالةُ المورد غير المستعمل
            // لتصعيب الهندسة العكسية للـAPK. (كان معطَّلاً «للتسليم السريع».)
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(getDefaultProguardFile("proguard-android-optimize.txt"), "proguard-rules.pro")
        }
        getByName("debug") {
            // AMIAL-FCM-001: أُزيل applicationIdSuffix = ".debug".
            // الحزمة المسجّلة في Firebase هي amialpay.com فقط؛ ومع اللاحقة
            // تصير حزمة نسخة التطوير amialpay.com.debug فيفشل بناء debug
            // بـ "No matching client found for package name" — ولو نجح لما وصلت
            // إشعارة واحدة أثناء الاختبار.
            versionNameSuffix = "-debug"
        }
    }
}

flutter {
    source = "../.."
}

dependencies {
    coreLibraryDesugaring("com.android.tools:desugar_jdk_libs:2.1.4")
    // AMIAL-FCM-001: أُزيل التثبيت اليدوي firebase-messaging:23.4.1 (بقايا القالب).
    // إضافة firebase_messaging لـ Flutter تجلب نسختها المتوافقة، والتثبيت اليدوي
    // على نسخة أقدم يخاطر بخلط إصدارات Firebase داخل البناء الواحد.
    implementation("com.google.mlkit:face-detection:16.1.5")
    implementation("com.google.mlkit:barcode-scanning:17.0.2")
}
