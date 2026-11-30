#!/usr/bin/env python3
"""AMIAL-AXIS4-INVENTORY — حصرُ ملفات OTP واعتمادياتها آليًا.

لا يعتمد على قائمة يدوية فقط: يبحث عن كل ملفٍّ مذكورٍ في التدقيق بالاسم،
ثم يستخرج اعتمادياته الداخلية (use App\\…) لبناء رسمٍ مُبسّط للاستدعاء.
"""

import os
import re
import sys
from collections import Counter, defaultdict

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
APP = os.path.join(ROOT, "app")

# أسماء الملفات المطلوبة في المحور الرابع (اختصارات من الوثيقة).
WANTED = [
    "OtpDispatcher.php", "SmsModule.php", "WhatsappModule.php", "SmsGateway.php",
    "ProviderRegistry.php", "AbstractProvider.php", "PrivateSmsGateProvider.php",
    "SmsGateProvider.php", "Msg91SmsProvider.php", "TwilioSmsProvider.php",
    "MetaCloudProvider.php", "OTPController.php", "CustomerAuthController.php",
    "UnifiedAuthController.php", "UnifiedAuthService.php",
    "AccountOpeningContractController.php", "CustomerOpeningResumeController.php",
    "EmailRegistrationController.php", "ProgressiveRegistrationController.php",
    "EmailIdentityService.php", "TransactionPinService.php", "PasswordResetController.php",
    "PasswordResetGuard.php", "OtpPolicy.php", "DemoNumberRegistry.php", "User.php",
    "PhoneVerification.php", "Phone.php", "PerUserRateLimit.php", "CheckDeviceId.php",
    "DeviceVerifyMiddleware.php", "EnforceIdempotency.php", "VerifyMuwathaqSignature.php",
    "Authenticate.php", "InactiveAuthCheck.php", "AuditService.php", "AuditDecision.php",
    "AuditVocabulary.php", "AuditChainVerify.php", "AuditDecisionsController.php",
    "PiiAccessAuditService.php", "WhatsappAuditLog.php", "SendMuwathaqWelcomeEmailJob.php",
    "SendTransactionNotificationJob.php", "SendAmialNotificationPushJob.php",
    "NotificationService.php", "NotificationDeliveryLogService.php", "BusinessOutbox.php",
    "BusinessOutboxEvent.php", "WhatsappApiClient.php", "WhatsappWebhookController.php",
    "WhatsappPinController.php", "WhatsappAccountLinkingService.php",
    "WhatsappSessionManager.php", "WhatsappMoneyLimit.php", "WhatsappMessageFormatter.php",
    "OtpCenterController.php", "EmailOtpController.php", "EmailOtpService.php",
    "OtpIssuanceBudget.php", "AccountActivationController.php",
    "AccountOpeningProgressController.php", "OpeningPhoneOtpService.php",
    "UserEmailIdentityObserver.php", "MuwathaqOpeningProgressService.php",
    "MuwathaqProvisioningService.php", "MuwathaqWelcomeEmailService.php",
]

USE_RE = re.compile(r"^use\s+App\\([A-Za-z0-9_\\]+);", re.MULTILINE)


def php_files():
    for base, _, files in os.walk(APP):
        for f in files:
            if f.endswith(".php"):
                yield os.path.join(base, f)


def main():
    found = defaultdict(list)
    for path in php_files():
        found[os.path.basename(path)].append(path)

    edges = {}
    for path in php_files():
        src = open(path, encoding="utf-8", errors="ignore").read()
        edges[path] = [m.replace("\\", "/") for m in USE_RE.findall(src)]

    existing = {os.path.relpath(p, ROOT) for p in edges}
    rows, missing = [], []
    for name in WANTED:
        hits = found.get(name, [])
        if not hits:
            missing.append(name)
            continue
        p = hits[0]
        src = open(p, encoding="utf-8", errors="ignore").read()
        rows.append({
            "name": name,
            "path": os.path.relpath(p, ROOT),
            "lines": src.count("\n") + 1,
            "deps": len(edges[p]),
            "app_deps": [d for d in edges[p] if d.split("/")[0] in {"Services", "Models", "Http", "Jobs", "Observers", "Support", "CentralLogics", "Traits", "Console"}],
        })

    inbound = Counter()
    for path, deps in edges.items():
        for d in deps:
            for cand in existing:
                if cand.startswith("app/" + d + ".php"):
                    inbound[cand] += 1

    out = ["# حصر ملفات OTP والاعتماديات (المحور الرابع)", "",
           f"- ملفات مطلوبة: **{len(WANTED)}** · موجودة: **{len(rows)}** · مفقودة: **{len(missing)}**",
           f"- ملفات PHP في `app/`: **{len(existing)}**", "", "## الملفات", "",
           "| الملف | المسار | أسطر | اعتماديات داخلية |", "| --- | --- | ---: | ---: |"]
    for r in sorted(rows, key=lambda x: -x["lines"]):
        out.append(f"| {r['name']} | `{r['path']}` | {r['lines']} | {len(r['app_deps'])} |")

    if missing:
        out += ["", "## مفقود من الشجرة الحالية", ""] + [f"- `{m}`" for m in missing]

    out += ["", "## الأكثر استيرادًا (call graph وارد)", "", "| الملف | عدد المستوردين |", "| --- | ---: |"]
    for path, n in inbound.most_common(12):
        out.append(f"| `{path}` | {n} |")

    # §19 — ملفاتٌ تمسّ OTP ولم تُذكر في قائمة التدقيق: قد تكون فجوة.
    missed = []
    for path, deps in edges.items():
        name = os.path.basename(path)
        if name in WANTED:
            continue
        src = open(path, encoding="utf-8", errors="ignore").read()
        hits = len(re.findall(r"otp_challenges|otp_issuance|phone_verifications|EmailOtpService|OtpPolicy|OtpIssuanceBudget", src))
        if hits:
            missed.append((hits, os.path.relpath(path, ROOT)))

    missed.sort(reverse=True)
    out += ["", "## ملفات تمسّ OTP وغير مذكورة في القائمة (مرشحة للفحص)", "",
            "| الملف | إشارات |", "| --- | ---: |"]
    for hits, path in missed[:15]:
        out.append(f"| `{path}` | {hits} |")

    print(f"missed_candidates={len(missed)}")
    md = "\n".join(out) + "\n"
    open(os.path.join(ROOT, "..", "docs", "OTP_FILE_INVENTORY.md"), "w", encoding="utf-8").write(md)

    print(f"wanted={len(WANTED)} found={len(rows)} missing={len(missing)} php_files={len(existing)}")
    if missing:
        print("MISSING:", ", ".join(missing))
    return 0 if not missing else 1


if __name__ == "__main__":
    sys.exit(main())
