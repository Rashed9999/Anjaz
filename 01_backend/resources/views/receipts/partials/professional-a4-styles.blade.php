{{--
    AMIAL-DOCUMENT-UI-003 — طبقة العرض المشتركة للمستندات المالية.

    القالب يحافظ على هوية أميال الأزرق/الذهبي، ويأخذ من المرجع المرفق
    كثافة المعلومات، وضوح الرقم المرجعي، شريط الحالة، ومنطقة التحقق.
    لا تُضمّن هنا أية بيانات عميل، لذلك يمكن إعادة استخدامه بأمان.
--}}
<style>
    @page { margin: 13mm 14mm 14mm; }
    body { color: #172033; background: #fff; }
    .top-rule, .top {
        height: 9px !important;
        margin: -13mm -14mm 16px !important;
        background: linear-gradient(90deg, #021f5c 0%, #053391 72%, #feca1e 72%, #feca1e 100%) !important;
    }
    .header { border-bottom: 1px solid #dbe3f0; padding-bottom: 11px; }
    .doc-name h1, .doc-title h1, .seller-name, .section-title,
    .verify-title, .verify-code { color: #053391 !important; }
    .meta {
        border: 1px solid #d8e0ed !important;
        border-radius: 5px;
        background: #f7f9fc !important;
    }
    .meta td { border-color: #d8e0ed !important; }
    .status {
        color: #0f7a46 !important;
        background: #e3f3e5 !important;
        border-color: #b7ddc3 !important;
    }
    .amount-card {
        border: 1px solid #d8e0ed !important;
        border-right: 7px solid #feca1e !important;
        background: linear-gradient(115deg, #ffffff 0%, #f7f9fc 100%) !important;
    }
    .amount-main { color: #053391 !important; }
    .parties td { border-color: #d8e0ed !important; }
    .details tr:nth-child(even) td, .items tbody tr:nth-child(even) td {
        background: #f8fafc !important;
    }
    .items th {
        color: #fff !important;
        background: #053391 !important;
        border-bottom: 3px solid #feca1e;
    }
    .totals .grand td {
        color: #053391 !important;
        background: #eef3ff !important;
        border-color: #053391 !important;
    }
    .verification, .verify {
        margin-top: 18px !important;
        padding: 12px !important;
        border: 1px solid #d8e0ed !important;
        border-right: 5px solid #053391 !important;
        background: #f8fafc;
    }
    .qr {
        padding: 4px;
        border: 1px solid #d8e0ed;
        background: #fff;
    }
    .notice, .legal, .footer { color: #667085 !important; }
    .document-security-note {
        margin-top: 10px;
        padding: 7px 10px;
        color: #4b566b;
        background: #fff9df;
        border-right: 3px solid #feca1e;
        font-size: 7.8pt;
    }
</style>
