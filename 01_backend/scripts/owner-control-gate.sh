#!/usr/bin/env bash
#
# scripts/owner-control-gate.sh — بوابة تحكّم المالك (AMIAL-OWNER-CONTROL-360).
#
# تُشغّل حزم الاختبارات التي تحرس ثغرات هذه الدفعة، وتطبع عددًا لكلّ حزمة،
# وتخرج بصفرٍ فقط إذا نجحت كلُّها. وتصلح للتشغيل المحلي وفي CI على SHA واحد.
#
#   bash scripts/owner-control-gate.sh
#
set -uo pipefail
cd "$(dirname "$0")/.."

PASS=0; FAIL=0; TOTAL_T=0
run() {
  local label="$1" filter="$2"
  local out rc
  out=$(php -d memory_limit=3072M artisan test --filter="$filter" 2>&1); rc=$?
  local line; line=$(printf '%s\n' "$out" | grep -E "^  Tests: " | tail -1)
  if [[ $rc -eq 0 ]]; then
    printf '  \033[32m✓\033[0m %-46s %s\n' "$label" "${line:-passed}"
    PASS=$((PASS+1))
  else
    printf '  \033[31m✗\033[0m %-46s %s\n' "$label" "${line:-FAILED}"
    printf '%s\n' "$out" | grep -E "FAILED|✗|SQLSTATE" | head -6 | sed 's/^/      /'
    FAIL=$((FAIL+1))
  fi
}

echo "بوابة تحكّم المالك — $(date '+%F %T')"
echo

run "دورة حياة الحملة (F)"            "CharityCampaignLifecycleTest"
run "سقف الاسترداد الموحَّد (B)"        "TransactionRefundInvariantTest"
run "دليل تمويل الخزينة (C)"           "TreasuryFundingEvidenceTest"
run "أهلية معتمِد الخزينة (C)"          "TreasuryMakerCheckerTest"
run "استعادة الهاتف المفقود (A)"        "AccountRecoveryTest"
run "قرار الهوية الحرج (E)"            "KycAuditCriticalityTest"
run "منع الترقية الذاتية (I)"           "OperatorRolesAssignmentTest"
run "الإشعارات: لا بثّ عند التحرير (K)"  "NotificationAdminDeliveryTest"
run "دورة الحادث الأمنيّ (J)"            "SecurityAlertLifecycleTest"
run "الدفع الآمن: الحسم مرّة واحدة (H)"   "SafePaymentAdminAuditTest"
run "أرباح المنصّة: السياسة والسحب (C)"   "ProfitDistributionControlTest"
run "سجلّ التصنيف وحارساه"              "OwnerActionRegistryTest"
run "أسماء المسارات في القوالب"          "AdminRouteReferenceGuardTest"
run "عزل التجار المجمّدين"                "MerchantAdminFreezeIsolationTest"

echo
echo "النتيجة: ${PASS} حزمة ناجحة · ${FAIL} ساقطة"
[[ $FAIL -eq 0 ]] || exit 1
