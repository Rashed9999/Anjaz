<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * AMIAL-PROD-READINESS-001 — **بوّابةٌ لا تُطلَق على الفرع المنشور ليست بوّابة.**
 *
 * ══════════════════════════════════════════════════════════════════════
 * **الثمن — قِيس في تدقيق الجاهزيّة، ولم يُكتشف قبله:**
 *
 *   $ git ls-remote --heads origin
 *   refs/heads/claude/project-code-review-yjagv
 *   refs/heads/claude/project-development-continuation-7oxhip
 *
 *   $ head -8 .github/workflows/ci.yml
 *   on: push: branches: [main, develop]
 *
 * **لا `main` ولا `develop` على origin.** فالبوّابةُ — أربعُ وظائفَ فيها
 * بناءُ صورةٍ وتحليلُ Flutter واختباراتُ الخادم كلُّها — **لم تُطلَق مرّةً
 * واحدةً على شيفرةٍ دُفعت**. وآخرُ تشغيلٍ مسجَّلٌ في ١٠ يونيو، والعشرُ
 * الأخيرةُ كلُّها `failure`، وأسماءُ وظائفها لا تطابق `ci.yml` الحاليّ —
 * أي أنّ الملفّ أُعيدت كتابتُه بعده، فما في المستودع اليوم لم يُشغَّل قطّ.
 *
 * ══════════════════════════════════════════════════════════════════════
 * **وهذا نمطُ العطل الأكثر تكراراً في المشروع واقعاً على البوّابة نفسِها:**
 * مبنيٌّ ولا يُوصَل إليه. وهو أخطرُ هنا من أيّ مكانٍ آخر — لأنّ الأداةَ
 * التي تُفترض حارساً هي التي غابت، **وخضرةُ المستودع كانت خضرةَ صمتٍ لا
 * خضرةَ نجاح**.
 *
 * Current policy: every pull request is tested, and only main also runs on push.
 * A draft PR or manual full_ci is the supported feature-branch validation entry.
 */
class DeploymentGateGuardTest extends TestCase
{
    private function workflow(): string
    {
        $path = base_path('../.github/workflows/ci.yml');

        $this->assertFileExists($path, 'ملفُّ البوّابة اختفى — فلا فحصَ آليٌّ إطلاقاً');

        return (string) file_get_contents($path);
    }

    /** @test */
    public function full_ci_runs_once_per_feature_update_and_on_every_production_push(): void
    {
        $workflow = \Symfony\Component\Yaml\Yaml::parse($this->workflow());
        $triggers = $workflow['on'] ?? $workflow[1] ?? [];

        $this->assertSame(['main'], $triggers['push']['branches'] ?? [],
            'Only production pushes should start full CI; feature branches use PR checks.');
        $this->assertSame(['**'], $triggers['pull_request']['branches'] ?? [],
            'Every PR target must retain full CI coverage.');
        $this->assertArrayNotHasKey('paths', $triggers['pull_request']);
        $this->assertArrayNotHasKey('paths-ignore', $triggers['pull_request']);
        $this->assertArrayHasKey('workflow_dispatch', $triggers);
        $this->assertTrue($workflow['concurrency']['cancel-in-progress'] ?? false);
        $this->assertStringContainsString('github.run_id', $workflow['concurrency']['group'] ?? '');
    }

    /**
     * @test
     *
     * **والبوّابةُ تبني الصورةَ المنشورةَ لا أختَها فقط.**
     *
     * ══════════════════════════════════════════════════════════════════
     * `DEPLOY_COOLIFY.md` يقول «Build Pack = Dockerfile»، والبوّابةُ كانت
     * تبني `Dockerfile.prod` وحدَه. **فما يُفحَص غيرُ ما يُشحَن.**
     *
     * وقد كلّف هذا عطلاً من قبل بنصّه: تعليقٌ في `docker/entrypoint.sh`
     * يقول إنّ إصلاح مجلّدات PDF «كان في entrypoint.prod.sh وحده، وهذا
     * الملفّ هو المُستعمَل فعلاً — فلم يكن يصل».
     */
    public function the_gate_builds_the_image_that_actually_ships(): void
    {
        $yml = $this->workflow();

        // **يُقرأ من وظيفة البناء وحدَها** — ذكرُ الاسم في تعليقٍ في أعلى
        // الملفّ ليس بناءً. (وهذا نصُّ القاعدة الثانية: حارسٌ يمرّ على
        // تعليقٍ عربيٍّ يصف العطل هو ما وقع في هذا المشروع من قبل.)
        if (! preg_match('/^  docker:\s*$(.*?)(?=^  \w|\z)/ms', $yml, $m)) {
            $this->fail('لا وظيفةَ بناءِ صورةٍ في البوّابة إطلاقاً');
        }

        // تُنزع التعليقاتُ من كتلة الوظيفة نفسِها للسبب نفسِه.
        $job = preg_replace('/^\s*#.*$/m', '', $m[1]);

        // الاسمان يُلتقطان سواءٌ أكانا في مصفوفةٍ أم في خطوتين منفصلتين.
        $this->assertMatchesRegularExpression('/\bDockerfile\b(?!\.prod)/', $job,
            'البوّابةُ لا تبني `Dockerfile` — وهو ما ينشره Coolify. '
            . 'فصورةٌ تُفحَص وأخرى تُشحَن.');

        $this->assertStringContainsString('Dockerfile.prod', $job,
            'البوّابةُ لا تبني `Dockerfile.prod` — والملفّان يتباعدان بلا حارس');
    }

    /**
     * @test
     *
     * **بوابتا الإنتاج تتبعان `main` بعد اعتماد الفرع الرئيسي.**
     *
     * فنجاح CI على main لا يكفي إذا ظلّ النشر وإصدار APK مربوطين بفرعٍ قديم.
     * تُقرأ كتلة كل وظيفة وحدها، لا تعليقٌ أعلى الملف.
     */
    public function production_deploy_and_android_publication_are_pinned_to_main(): void
    {
        $yml = $this->workflow();

        foreach (['publish-android', 'deploy'] as $name) {
            $pattern = '/^  ' . preg_quote($name, '/') . ':\\s*$(.*?)(?=^  \\w|\\z)/ms';

            $this->assertSame(1, preg_match($pattern, $yml, $match),
                "وظيفة «{$name}» مفقودة من بوابة الإنتاج");

            $job = (string) preg_replace('/^\\s*#.*$/m', '', $match[1]);

            $this->assertStringContainsString("refs/heads/main", $job,
                "وظيفة «{$name}» لا تعمل على الفرع الرئيسي main");

            $this->assertStringNotContainsString("claude/project-code-review-yjagv", $job,
                "وظيفة «{$name}» ما زالت مرتبطة بفرع النشر القديم");
        }

        $this->assertStringContainsString('BRANCH = "main"', $yml,
            'فحص Coolify وقت النشر لا يتحقق من الفرع الرئيسي main');
    }

    /**
     * @test
     *
     * نشر APK العام لا يتجاوز الفحص البنيوي الإلزامي؛ فنجاح بناء التطبيق
     * والباكند وحدهما لا يكفي إذا فشل فحص المصدر أو تعارضات الدمج.
     */
    public function android_publication_waits_for_every_required_ci_gate(): void
    {
        $yml = $this->workflow();

        if (! preg_match('/^  publish-android:\s*$(.*?)(?=^  \w|\z)/ms', $yml, $m)) {
            $this->fail('وظيفة نشر APK غير موجودة في بوابة الإنتاج');
        }

        $job = (string) preg_replace('/^\s*#.*$/m', '', $m[1]);

        $this->assertStringContainsString(
            'needs: [structural, apk, backend, flutter, docker, dependency-audit]',
            $job,
            'نشر APK لا ينتظر جميع فحوص الإصدار الإلزامية'
        );
    }

    /**
     * موقع الويب منتجٌ مستقل عن تطبيق Flutter. فاختبار ترجمة أو واجهة في
     * الجوال لا يجوز أن يمنع نشر إصلاح باكند اجتاز اختبارات الباكند وبناء
     * صورة Docker؛ وإلا يبقى الموقع متوقفاً بسبب عدّاد نصوص في التطبيق.
     */
    public function website_deploy_is_not_blocked_by_mobile_tests(): void
    {
        $yml = $this->workflow();

        if (! preg_match('/^  deploy:\s*$(.*?)(?=^  \w|\z)/ms', $yml, $m)) {
            $this->fail('وظيفة نشر Coolify غير موجودة في البوابة');
        }

        $job = (string) preg_replace('/^\s*#.*$/m', '', $m[1]);

        $this->assertDoesNotMatchRegularExpression('/needs:\s*\[[^\]]*\bflutter\b[^\]]*\]/', $job,
            'نشر الموقع ينتظر اختبار Flutter — فتعطل تطبيق الجوال يمنع إصلاح موقع الويب');

        foreach (['structural', 'backend', 'docker'] as $required) {
            $this->assertMatchesRegularExpression('/needs:\s*\[[^\]]*\b' . preg_quote($required, '/') . '\b[^\]]*\]/', $job,
                "نشر الموقع لا ينتظر «{$required}» — سيُنشر ما لم يُفحص");
        }
    }

    // ══════════════════════════════════════════════════════════════════
    //  حاجزُ APP_DEBUG — **في الملفّ المنشور، ومُجرَّبٌ بالتشغيل لا بالقراءة**
    // ══════════════════════════════════════════════════════════════════

    /**
     * يُشغّل منطقَ الحاجز وحدَه: تُقتطع الكتلةُ من `entrypoint.sh` وتُنفَّذ
     * في `sh` ببيئةٍ مصنوعة. **فقراءةُ النصّ تُثبت وجودَ الحاجز، والتشغيلُ
     * وحدَه يُثبت أنّه يحجب.**
     *
     * @param  array<string,string>  $env
     */
    private function runDebugGuard(array $env): int
    {
        $src = (string) file_get_contents(base_path('docker/entrypoint.sh'));

        $start = strpos($src, 'EFFECTIVE_DEBUG="${APP_DEBUG:-}"');
        $end = strpos($src, '# ── بدء الخادم فوراً');

        $this->assertNotFalse($start, 'حاجزُ APP_DEBUG اختفى من entrypoint.sh');
        $this->assertNotFalse($end, 'تعذّر تحديدُ نهاية كتلة الحاجز');

        $block = substr($src, $start, $end - $start);

        $dir = sys_get_temp_dir() . '/amial-guard-' . bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents($dir . '/g.sh', "#!/bin/sh\nENV_FILE=\"\$PWD/.env\"\n" . $block . "\nexit 0\n");

        // ملفُّ بيئةٍ حقيقيّ حين يطلبه المشهد — فالحاجزُ يقرؤه حين تغيب
        // متغيّراتُ الغلاف، وهي حالةُ Coolify حين يُنسى الضبط.
        if (isset($env['__ENV_FILE_DEBUG'])) {
            file_put_contents($dir . '/.env', "APP_KEY=x\nAPP_DEBUG={$env['__ENV_FILE_DEBUG']}\n");
            unset($env['__ENV_FILE_DEBUG']);
        }

        // **البيئةُ تُفرَّغ أوّلاً (`env -i`).** فعمليّةُ الاختبار نفسُها
        // تحمل `APP_DEBUG=true` (من `.env` عبر Dotenv)، فتتسرّب إلى الغلاف
        // الابن ويُحجَب مشهدُ «لا متغيّرَ إطلاقاً» وهو سليم. **وحارسٌ
        // يقيس بيئةَ من يشغّله لا بيئةَ ما يفحصه يكذب في الاتّجاهين.**
        $prefix = 'env -i PATH=/usr/bin:/bin ';
        foreach ($env as $k => $v) {
            // الاسمُ لا يُقتبَس — `'K'=v` ليس إسناداً في sh بل أمرٌ مجهول (١٢٧).
            $prefix .= $k . '=' . escapeshellarg($v) . ' ';
        }

        $cmd = 'cd ' . escapeshellarg($dir) . ' && ' . $prefix . ' sh g.sh >/dev/null 2>&1; echo $?';
        $code = (int) trim((string) shell_exec($cmd));

        array_map('unlink', glob($dir . '/*') ?: []);
        @unlink($dir . '/.env');
        @rmdir($dir);

        return $code;
    }

    /**
     * @test
     *
     * **ثلاثُ بوّاباتٍ بعتبةٍ واحدةٍ لتحليل Dart.**
     *
     * ══════════════════════════════════════════════════════════════════
     * **الثمن — ظهر في أوّل تشغيلٍ للبوّابة بعد إصلاح P0-١:**
     *
     *   flutter analyze  →  133 issues found  →  exit 1
     *   (صفر خطأ · ١٣ تحذير · ١٢٠ ملاحظة)
     *
     * و`codemagic.yaml` — **وهو الذي يبني التطبيقَ المشحون** —
     * و`scripts/verify.sh` كلاهما يعدّ `error •` وحدَها، بسببٍ مكتوبٍ
     * فيهما: دلالةُ رمز خروج `flutter analyze` تختلف بين الإصدارات.
     *
     * **فكان CI الشاذَّ لا الأشدّ**: يمنع دمجاً يبني codemagic نسخته بلا
     * شكوى. وثلاثُ عتباتٍ تُنتج «أخضرُ هنا وأحمرُ هناك» — وهو ما يُدرَّب
     * النظرُ على تجاهله، فتموت البوّابةُ الثلاثُ معاً.
     *
     * ولا يُقاس تطابقُ النصّ — تُقاس **العتبة**: أنّ الثلاثة يعدّون
     * `error •` ولا يعتمدون رمزَ الخروج المجرَّد.
     */
    public function all_three_gates_use_the_same_dart_threshold(): void
    {
        $sources = [
            'ci.yml' => base_path('../.github/workflows/ci.yml'),
            'codemagic.yaml' => base_path('../codemagic.yaml'),
            'verify.sh' => base_path('scripts/verify.sh'),
        ];

        foreach ($sources as $name => $path) {
            $this->assertFileExists($path, "«{$name}» مفقود");

            $src = (string) file_get_contents($path);

            $this->assertMatchesRegularExpression("~error •~", $src,
                "«{$name}» لا يعدّ `error •` — فعتبتُه غيرُ عتبة أختيه، "
                . 'و«أخضرُ هنا وأحمرُ هناك» يُميت البوّاباتِ الثلاث');

            // **ولا يُترَك `flutter analyze` مجرّداً يقرّر بنفسه.**
            $this->assertDoesNotMatchRegularExpression(
                '~run:\s*flutter analyze\s*$~m', $src,
                "«{$name}» يعتمد رمزَ خروج `flutter analyze` المجرّد — "
                . 'ودلالتُه تختلف بين الإصدارات، فيسقط على ملاحظةٍ أسلوبيّة');
        }
    }

    /**
     * @test
     *
     * **وتجهيزُ بيئة CI يُنشئ ما لا يتتبّعه git.**
     *
     * `storage/` كلُّه مُتجاهَل، فلا وجودَ له في نسخة CI — و`passport:keys`
     * يكتب فيه مباشرةً. سقط الباكندُ عليه في أوّل تشغيلٍ حقيقيّ:
     *
     *   file_put_contents(…/storage/oauth-public.key): No such file or directory
     *
     * ولا يظهر محلّيّاً: المجلّدُ قائمٌ على جهاز التطوير منذ أوّل تشغيل.
     */
    public function the_ci_environment_creates_the_untracked_storage_tree(): void
    {
        // **تُنزع التعليقاتُ أوّلاً.** التعليقُ الشارحُ أعلى الخطوة يذكر
        // `passport:keys` بنصّه، فيجده `strpos` قبل الأمر الحقيقيّ ويُقاس
        // ترتيبٌ لا وجودَ له. (سقط هذا الحارسُ بذلك في أوّل تشغيل — وهو
        // الفخُّ نفسُه الذي وقع في هذا المشروع أربعَ مرّاتٍ الآن.)
        $yml = (string) preg_replace('~^\s*#.*$~m', '', $this->workflow());

        $keys = strpos($yml, 'passport:keys');
        $mkdir = strpos($yml, 'mkdir -p storage');

        $this->assertNotFalse($mkdir,
            'البوّابةُ لا تُنشئ شجرةَ storage — و`passport:keys` يكتب فيها فيسقط');

        $this->assertLessThan($keys, $mkdir,
            'شجرةُ storage تُنشأ **بعد** `passport:keys` — والترتيبُ هنا شرطُ عمل');
    }

    /**
     * @test
     *
     * **الحاجزُ يحجب** — وهو نصفُ الفحص الذي يُنسى.
     */
    public function the_deployed_entrypoint_refuses_to_serve_with_debug_on(): void
    {
        $this->assertSame(1, $this->runDebugGuard(['APP_DEBUG' => 'true']),
            'الصورةُ المنشورةُ تُقدّم الخدمةَ وAPP_DEBUG=true — '
            . 'فأثرُ كلّ استثناءٍ يُعرض لأيّ مستخدمٍ في منصّةٍ ماليّة');
    }

    /**
     * @test
     *
     * **ويقرأ `.env` حين يغيب متغيّرُ الغلاف** — وهي حالةُ Coolify نفسِها:
     * المتغيّرُ غيرُ مضبوطٍ في اللوحة، والقيمةُ في الملفّ.
     */
    public function the_guard_reads_the_env_file_when_the_shell_variable_is_absent(): void
    {
        $this->assertSame(1, $this->runDebugGuard(['__ENV_FILE_DEBUG' => 'true']),
            'الحاجزُ يقرأ متغيّرَ الغلاف وحدَه — فقيمةٌ في .env تمرّ من تحته');
    }

    /**
     * @test
     *
     * **ولا يحجب ما لا ينبغي حجبُه** — حارسٌ يمنع كلَّ شيءٍ يُنزَع بعد يوم.
     */
    public function the_guard_lets_a_correct_deployment_and_local_dev_through(): void
    {
        $this->assertSame(0, $this->runDebugGuard(
            ['APP_DEBUG' => 'false', 'APP_ENV' => 'production']),
            'نشرةٌ سليمةٌ (APP_DEBUG=false) تُحجَب — الحاجزُ يشلّ الإنتاج');

        $this->assertSame(0, $this->runDebugGuard([]),
            'بيئةٌ بلا APP_DEBUG إطلاقاً تُحجَب — وهي الحالةُ الافتراضيّة');

        // بيئةُ الديمو المحلّيّة: debug مفتوحٌ عن قصدٍ ومصرَّحٌ به.
        $this->assertSame(0, $this->runDebugGuard(
            ['APP_DEBUG' => 'true', 'APP_ENV' => 'local', 'AMIAL_ALLOW_DEBUG' => 'true']),
            'منفذُ AMIAL_ALLOW_DEBUG لا يعمل — فتنكسر بيئةُ التطوير المحلّيّة');
    }

    /**
     * @test
     *
     * **ومنفذُ الخروج مضبوطٌ حيث يُحتاج** — وإلّا سقط `docker compose up`
     * المحلّيُّ وقتَ أوّل تشغيل، ولا أحدَ يعرف لماذا.
     */
    public function the_local_demo_declares_its_debug_exemption(): void
    {
        $compose = (string) file_get_contents(base_path('docker-compose.yml'));

        $this->assertStringContainsString('AMIAL_ALLOW_DEBUG', $compose,
            'بيئةُ الديمو تعمل بـ APP_DEBUG=true (‏.env.demo:10) ولا تُصرّح '
            . 'بالمنفذ — فالحاجزُ سيوقفها');
    }
}
