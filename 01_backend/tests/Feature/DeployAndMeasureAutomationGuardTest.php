<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * AMIAL-CD-TRIGGER-001 · AMIAL-READINESS-METER-002 — **آخرُ بابين يُفتَحان
 * باليد.**
 *
 * ══════════════════════════════════════════════════════════════════════
 * **الثمنُ الذي دُفع، بنصّ صاحب المشروع:** «منذ أيّامٍ وأنا لم أستطع عملَ
 * بناءٍ للتطبيق أو نشرَ المشروع... بسبب لم أسمع تمّ الدفع.... فقط
 * البوّابات».
 *
 * وقِيس فكان الدفعُ واصلاً كلَّه، والأبوابُ بعده مغلقة:
 *
 *     codemagic.yaml  →  صفرُ triggering        ⇒ الدفعُ لا يبني
 *     Coolify         →  Source: Manual         ⇒ الدفعُ لا ينشر
 *     amial:readiness →  لا يجري إلّا إن كُتب   ⇒ الجاهزيّةُ لا تُقاس
 *
 * **وبابٌ يُفتَح باليد يُنسى.** فتبقى الشيفرةُ الجديدةُ في git والقديمةُ
 * تخدم العملاء، ولا سطرَ في أيّ مكانٍ يقول ذلك.
 *
 * ══════════════════════════════════════════════════════════════════════
 * **ولا يُضبَط Coolify من مستودع** — هو لوحةٌ خارجيّة. لكنّه يقبل خطّافَ
 * عبر API مصادق عليه. بعد نجاح بوابات فرع النشر، يجب إثبات قبول الطلب
 * واكتمال نشر النسخة المختبرة وصحة التطبيق، لا مجرد قبول HTTP.
 *
 * والقياسُ صار مجدوَلاً على الخادم، **حيث تُقاس الشروطُ كلُّها** فيصير
 * الرقمُ محسوباً لا مجهولاً.
 */
class DeployAndMeasureAutomationGuardTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string,mixed> */
    private function ci(): array
    {
        $path = base_path('../.github/workflows/ci.yml');

        $this->assertFileExists($path, 'اختفى ملفُّ البوّابة');

        return (array) Yaml::parseFile($path);
    }

    /** @return array<string,mixed> */
    private function deployJob(): array
    {
        $jobs = (array) ($this->ci()['jobs'] ?? []);

        $this->assertArrayHasKey('deploy', $jobs,
            'لا وظيفةَ نشرٍ في البوّابة — فالدفعُ لا ينشر، ويقف كلُّ التزامٍ '
            . 'حتّى يفتح إنسانٌ لوحةَ Coolify');

        return (array) $jobs['deploy'];
    }

    // ══════════════════════════════════════════════════════════════════
    // ① النشرُ يُطلَق — وبعد البوّابة لا معها
    // ══════════════════════════════════════════════════════════════════

    /** @test */
    public function the_deploy_job_waits_for_every_web_release_gate(): void
    {
        // ══════════════════════════════════════════════════════════════
        // **ونشرٌ يسبق الفحصَ أسوأ من نشرٍ يدويّ.** اليدويُّ بطيءٌ ويشحن
        // المفحوص؛ وهذا سريعٌ ويشحن ما لم يُفحَص — إلى منصّةٍ ماليّةٍ حيّة.
        // ══════════════════════════════════════════════════════════════
        $needs = (array) ($this->deployJob()['needs'] ?? []);

        // الموقع (Laravel/Docker) والتطبيق منتجان مستقلان: فشل Flutter
        // يمنع APK معيباً، ولا يمنع إصلاحاً خادمياً اجتاز بواباته من الوصول
        // إلى الموقع. لذلك لا يُضاف إلى `needs` الخاصة بـCoolify.
        foreach (['structural', 'dependency-audit', 'backend', 'docker'] as $gate) {
            $this->assertContains($gate, $needs,
                "النشرُ لا ينتظر «{$gate}» — فيُشحَن ما لم يُفحَص");
        }

        $this->assertNotContains('flutter', $needs,
            'نشر الموقع ينتظر Flutter رغم استقلال التطبيق عن خدمة الويب؛ '
            . 'فيتعطّل إصلاح الخادم بسبب اختبار APK لا يخصّه');
    }

    /** @test */
    public function only_the_deployed_branch_triggers_a_release(): void
    {
        // فرع الإنتاج المعتمد في المستودع وCoolify هو `main`؛ يجب ألا
        // تسمح بوابة النشر بإطلاق نشر إنتاج من فرع تطوير آخر.
        $if = (string) ($this->deployJob()['if'] ?? '');

        $this->assertStringContainsString("refs/heads/main", $if,
            'بوابة النشر لا تقيّد النشر بفرع الإنتاج main');
        $this->assertStringNotContainsString('claude/project-code-review-yjagv', $if,
            'ما زالت بوابة النشر تسمح بفرع الإنتاج القديم');
    }

    private function deployScript(): string
    {
        return implode("\n", array_map(
            fn ($step) => (string) ($step['run'] ?? ''),
            (array) ($this->deployJob()['steps'] ?? [])
        ));
    }

    /** @test */
    public function missing_credentials_cannot_report_a_successful_deployment(): void
    {
        $steps = (array) ($this->deployJob()['steps'] ?? []);
        $env = array_merge(...array_map(fn ($step) => (array) ($step['env'] ?? []), $steps));
        $this->assertSame('${{ secrets.COOLIFY_API_TOKEN }}', $env['COOLIFY_API_TOKEN'] ?? null);
        $this->assertSame('${{ secrets.COOLIFY_DEPLOY_TOKEN }}', $env['COOLIFY_DEPLOY_TOKEN'] ?? null);

        $script = $this->deployScript();
        $this->assertMatchesRegularExpression(
            '~if not read_token or not deploy_token:\s+raise SystemExit\("Coolify credentials missing"\)~',
            $script
        );
        $this->assertStringNotContainsString('COOLIFY_DEPLOY_HOOK', $script);
    }

    /** @test */
    public function authenticated_api_failures_are_reported_without_leaking_response_bodies(): void
    {
        $script = $this->deployScript();
        $this->assertStringContainsString('"Authorization": "Bearer " + token', $script);
        $this->assertStringContainsString('method="GET" if body is None else "POST"', $script);
        $this->assertStringContainsString('class NoRedirect(urllib.request.HTTPRedirectHandler)', $script);
        $this->assertMatchesRegularExpression('~def redirect_request\([^\n]+\):\s+return None~', $script);
        $this->assertStringContainsString('build_opener(NoRedirect())', $script);
        $this->assertStringContainsString('if not 200 <= response.status < 300:', $script);
        $this->assertStringContainsString('except urllib.error.HTTPError as exc:', $script);
        $this->assertStringContainsString('rejected: HTTP {exc.code}', $script);
        $this->assertStringNotContainsString('exc.read()', $script);
        $this->assertStringNotContainsString('print(read_token', $script);
        $this->assertStringNotContainsString('print(deploy_token', $script);
    }

    /** @test */
    public function accepted_request_is_not_treated_as_a_healthy_release(): void
    {
        $script = $this->deployScript();
        $this->assertStringContainsString('head() != sha', $script);
        $this->assertStringContainsString('api("/deploy", deploy_token, {"uuid": uuid, "force": False})', $script);
        $this->assertStringContainsString('deployments[0].get("resource_uuid") != uuid', $script);
        $this->assertStringContainsString('api("/deployments/" + deployment)', $script);
        $this->assertStringContainsString('if state == "finished":', $script);
        $this->assertStringContainsString('if item.get("commit") != sha:', $script);
        $this->assertStringContainsString('Deployed commit does not match tested commit', $script);
        $this->assertStringContainsString('if api("/applications/" + uuid).get("status") == "running:healthy":', $script);
        $this->assertStringContainsString('Deployment verification timed out', $script);
    }

    // ══════════════════════════════════════════════════════════════════
    // ② والقياسُ يجري من تلقائه
    // ══════════════════════════════════════════════════════════════════

    /** @test */
    public function the_meter_runs_itself_on_the_server(): void
    {
        // ══════════════════════════════════════════════════════════════
        // **وقياسٌ يحتاج من يشغّله لا يُقاس.** الجاهزيّةُ تُعرف يومَ
        // يُسأل عنها لا يومَ تتغيّر — وهو العيبُ الذي وُجد المقياسُ
        // ليُصلحه: «حكمٌ يعتمد على من يكتبه لا يُراجَع ولا يُتابَع».
        // ══════════════════════════════════════════════════════════════
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'amial:readiness'));

        $this->assertNotEmpty($events,
            'المقياسُ غيرُ مجدوَل — فالرقمُ لا يُحسَب إلّا إن تذكّر أحدٌ أن يكتبه');
    }

    /** @test */
    public function an_incomplete_readiness_reaches_the_error_centre(): void
    {
        // ══════════════════════════════════════════════════════════════
        // **وملفُّ سجلٍّ ليس شاشة.** المصالحةُ كانت تجد الفرقَ ٠٢:٠٠
        // فتطبع سطراً في ملفٍّ لا يقرؤه أحد — والعطلُ نفسُه يتكرّر هنا
        // لو اكتفى المقياسُ بـ`readiness.log`.
        //
        // ويُجرَّب على الهدف: من جهاز التطوير سبعةُ شروطٍ مجهولةٌ
        // بالضرورة، وإنذارٌ يوميٌّ عنها يُعوّد القارئَ على التجاهل.
        // ══════════════════════════════════════════════════════════════
        $this->app['env'] = 'production';

        Artisan::call('amial:readiness');

        $this->assertDatabaseHas('system_errors', [
            'fingerprint' => hash('sha256', 'ops|readiness.incomplete'),
        ]);

        // **والوسيطُ الثالثُ في `assertDatabaseHas` اسمُ اتّصالٍ لا رسالة** —
        // ورسالةٌ فيه تُفسَّر قاعدةً غيرَ موجودة. (سقط الحارسُ عليها أوّلَ مرّة.)
        $this->assertNotNull(
            DB::table('system_errors')
                ->where('fingerprint', hash('sha256', 'ops|readiness.incomplete'))->first(),
            'الجاهزيّةُ ناقصةٌ ولا أثرَ في مركز الأعطال — فتبقى مجهولةً حتّى يُسأل عنها');
    }

    /** @test */
    public function the_dev_box_is_never_alarmed(): void
    {
        // **وسبعةُ شروطٍ مجهولةٌ هنا بالضرورة** — فإنذارٌ عنها كلَّ يومٍ
        // ضجيجٌ يدفن ما يصدق.
        Artisan::call('amial:readiness');

        $this->assertDatabaseMissing('system_errors', [
            'fingerprint' => hash('sha256', 'ops|readiness.incomplete'),
        ]);

        $this->assertNull(
            DB::table('system_errors')
                ->where('fingerprint', hash('sha256', 'ops|readiness.incomplete'))->first(),
            'جهازُ التطوير يرفع إنذارَ جاهزيّةٍ — وهو لا يُقاس منه أصلاً');
    }

    /** @test */
    public function a_complete_readiness_says_nothing(): void
    {
        // ══════════════════════════════════════════════════════════════
        // **ومن أغلق الصفَّ لا يُفتَح عليه ثانيةً بلا سبب.** لو نادى
        // المقياسُ `note` في كلّ حال لأعاد فتحَ ما أُغلق كلَّ صباح —
        // فيصير مركزُ الأعطال دفترَ حضورٍ لا شاشةَ أعطال.
        // ══════════════════════════════════════════════════════════════
        $src = (string) file_get_contents(
            app_path('Console/Commands/ReadinessScoreCommand.php'));
        $src = preg_replace('~/\*.*?\*/~s', '', $src) ?? '';
        $src = preg_replace('~^[ \t]*//[^\n]*$~m', '', $src) ?? '';

        $this->assertMatchesRegularExpression(
            '~if \(\$onTarget && ! \$ready\)~', $src,
            'الإنذارُ يُرفَع بلا شرطٍ — فيُفتَح كلَّ صباحٍ ما أُغلق، وتُقرأ '
            . 'الجاهزيّةُ التامّةُ عطلاً');
    }

    // ══════════════════════════════════════════════════════════════════

    /** @test */
    public function the_alert_names_what_is_missing(): void
    {
        // **وإنذارٌ يقول «لم تكتمل» بلا أن يقول ما الناقص يُرسل قارئَه
        // يبحث** — وهو ما يجعل اللافتةَ تُتجاهَل.
        $this->app['env'] = 'production';

        Artisan::call('amial:readiness');

        $row = DB::table('system_errors')
            ->where('fingerprint', hash('sha256', 'ops|readiness.incomplete'))
            ->first();

        $this->assertNotNull($row);

        $this->assertMatchesRegularExpression('~الناقص:\s*\S~u', (string) $row->message,
            'الإنذارُ لا يسمّي الشروطَ الناقصة');
    }
}
