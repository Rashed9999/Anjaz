# حصر ملفات OTP والاعتماديات (المحور الرابع)

- ملفات مطلوبة: **67** · موجودة: **67** · مفقودة: **0**
- ملفات PHP في `app/`: **1037**

## الملفات

| الملف | المسار | أسطر | اعتماديات داخلية |
| --- | --- | ---: | ---: |
| UnifiedAuthService.php | `app/Services/UnifiedAuthService.php` | 839 | 3 |
| CustomerAuthController.php | `app/Http/Controllers/Api/V1/Customer/Auth/CustomerAuthController.php` | 828 | 18 |
| AuditDecisionsController.php | `app/Http/Controllers/Admin/AuditDecisionsController.php` | 659 | 4 |
| EmailOtpService.php | `app/Services/Otp/EmailOtpService.php` | 655 | 2 |
| EmailOtpController.php | `app/Http/Controllers/Api/V1/Auth/EmailOtpController.php` | 607 | 6 |
| SmsGateway.php | `app/Traits/SmsGateway.php` | 603 | 2 |
| AuditVocabulary.php | `app/Support/AuditVocabulary.php` | 498 | 0 |
| WhatsappMessageFormatter.php | `app/Services/Whatsapp/WhatsappMessageFormatter.php` | 476 | 0 |
| AuditService.php | `app/Services/AuditService.php` | 430 | 1 |
| OtpCenterController.php | `app/Http/Controllers/Admin/OtpCenterController.php` | 416 | 4 |
| User.php | `app/Models/User.php` | 410 | 1 |
| SendTransactionNotificationJob.php | `app/Jobs/SendTransactionNotificationJob.php` | 343 | 3 |
| UnifiedAuthController.php | `app/Http/Controllers/Api/V1/Auth/UnifiedAuthController.php` | 339 | 2 |
| ProgressiveRegistrationController.php | `app/Http/Controllers/Api/V1/Auth/ProgressiveRegistrationController.php` | 312 | 12 |
| NotificationService.php | `app/Services/NotificationService.php` | 270 | 3 |
| WhatsappAccountLinkingService.php | `app/Services/Whatsapp/WhatsappAccountLinkingService.php` | 267 | 4 |
| TransactionPinService.php | `app/Services/TransactionPinService.php` | 255 | 1 |
| EmailIdentityService.php | `app/Services/EmailIdentityService.php` | 251 | 1 |
| PasswordResetController.php | `app/Http/Controllers/Api/V1/Customer/Auth/PasswordResetController.php` | 248 | 4 |
| MuwathaqOpeningProgressService.php | `app/Services/Muwathaq/MuwathaqOpeningProgressService.php` | 246 | 6 |
| SmsGateProvider.php | `app/Services/Messaging/Providers/Sms/SmsGateProvider.php` | 245 | 1 |
| Phone.php | `app/Support/Phone.php` | 239 | 0 |
| OtpPolicy.php | `app/Services/Otp/OtpPolicy.php` | 227 | 1 |
| WhatsappWebhookController.php | `app/Http/Controllers/Api/V1/Amial/WhatsappWebhookController.php` | 224 | 4 |
| OTPController.php | `app/Http/Controllers/Api/V1/OTPController.php` | 219 | 4 |
| WhatsappApiClient.php | `app/Services/Whatsapp/WhatsappApiClient.php` | 212 | 0 |
| AccountActivationController.php | `app/Http/Controllers/Api/V1/Auth/AccountActivationController.php` | 212 | 8 |
| SendAmialNotificationPushJob.php | `app/Jobs/SendAmialNotificationPushJob.php` | 211 | 3 |
| EnforceIdempotency.php | `app/Http/Middleware/EnforceIdempotency.php` | 208 | 2 |
| ProviderRegistry.php | `app/Services/Messaging/ProviderRegistry.php` | 167 | 2 |
| OpeningPhoneOtpService.php | `app/Services/Muwathaq/OpeningPhoneOtpService.php` | 164 | 5 |
| AbstractProvider.php | `app/Services/Messaging/AbstractProvider.php` | 155 | 1 |
| EmailRegistrationController.php | `app/Http/Controllers/Api/V1/Auth/EmailRegistrationController.php` | 155 | 6 |
| PrivateSmsGateProvider.php | `app/Services/Messaging/Providers/Sms/PrivateSmsGateProvider.php` | 152 | 2 |
| UserEmailIdentityObserver.php | `app/Observers/UserEmailIdentityObserver.php` | 152 | 2 |
| AuditChainVerify.php | `app/Console/Commands/AuditChainVerify.php` | 135 | 1 |
| VerifyMuwathaqSignature.php | `app/Http/Middleware/VerifyMuwathaqSignature.php` | 134 | 0 |
| OtpIssuanceBudget.php | `app/Services/Otp/OtpIssuanceBudget.php` | 134 | 0 |
| PiiAccessAuditService.php | `app/Services/PiiAccessAuditService.php` | 124 | 0 |
| WhatsappSessionManager.php | `app/Services/Whatsapp/WhatsappSessionManager.php` | 117 | 0 |
| NotificationDeliveryLogService.php | `app/Services/NotificationDeliveryLogService.php` | 114 | 0 |
| CheckDeviceId.php | `app/Http/Middleware/CheckDeviceId.php` | 109 | 1 |
| AccountOpeningProgressController.php | `app/Http/Controllers/Api/V1/Auth/AccountOpeningProgressController.php` | 106 | 3 |
| PerUserRateLimit.php | `app/Http/Middleware/PerUserRateLimit.php` | 105 | 0 |
| WhatsappPinController.php | `app/Http/Controllers/WhatsappPinController.php` | 103 | 2 |
| WhatsappMoneyLimit.php | `app/Services/Whatsapp/WhatsappMoneyLimit.php` | 103 | 1 |
| MuwathaqProvisioningService.php | `app/Services/Muwathaq/MuwathaqProvisioningService.php` | 100 | 1 |
| CustomerOpeningResumeController.php | `app/Http/Controllers/Api/V1/Auth/CustomerOpeningResumeController.php` | 92 | 4 |
| MuwathaqWelcomeEmailService.php | `app/Services/Muwathaq/MuwathaqWelcomeEmailService.php` | 80 | 4 |
| OtpDispatcher.php | `app/CentralLogics/OtpDispatcher.php` | 79 | 0 |
| PasswordResetGuard.php | `app/Services/Otp/PasswordResetGuard.php` | 72 | 1 |
| WhatsappModule.php | `app/CentralLogics/WhatsappModule.php` | 68 | 1 |
| AccountOpeningContractController.php | `app/Http/Controllers/Api/V1/Auth/AccountOpeningContractController.php` | 65 | 2 |
| SendMuwathaqWelcomeEmailJob.php | `app/Jobs/SendMuwathaqWelcomeEmailJob.php` | 65 | 3 |
| AuditDecision.php | `app/Models/AuditDecision.php` | 64 | 0 |
| SmsModule.php | `app/CentralLogics/SmsModule.php` | 59 | 1 |
| DeviceVerifyMiddleware.php | `app/Http/Middleware/DeviceVerifyMiddleware.php` | 57 | 0 |
| DemoNumberRegistry.php | `app/Services/Otp/DemoNumberRegistry.php` | 53 | 0 |
| InactiveAuthCheck.php | `app/Http/Middleware/InactiveAuthCheck.php` | 51 | 1 |
| Msg91SmsProvider.php | `app/Services/Messaging/Providers/Sms/Msg91SmsProvider.php` | 45 | 1 |
| WhatsappAuditLog.php | `app/Models/WhatsappAuditLog.php` | 38 | 0 |
| BusinessOutbox.php | `app/Services/BusinessGateway/BusinessOutbox.php` | 37 | 2 |
| PhoneVerification.php | `app/Models/PhoneVerification.php` | 36 | 0 |
| BusinessOutboxEvent.php | `app/Models/BusinessGateway/BusinessOutboxEvent.php` | 35 | 0 |
| TwilioSmsProvider.php | `app/Services/Messaging/Providers/Sms/TwilioSmsProvider.php` | 33 | 1 |
| Authenticate.php | `app/Http/Middleware/Authenticate.php` | 29 | 0 |
| MetaCloudProvider.php | `app/Services/Messaging/Providers/Whatsapp/MetaCloudProvider.php` | 26 | 0 |

## الأكثر استيرادًا (call graph وارد)

| الملف | عدد المستوردين |
| --- | ---: |
| `app/Models/User.php` | 340 |
| `app/Http/Controllers/Controller.php` | 229 |
| `app/Models/MerchantProfile.php` | 75 |
| `app/Services/AuditService.php` | 67 |
| `app/Models/EMoney.php` | 46 |
| `app/CentralLogics/Helpers.php` | 44 |
| `app/Models/PosUser.php` | 39 |
| `app/Models/KycDocument.php` | 35 |
| `app/Models/MerchantProduct.php` | 33 |
| `app/Models/Transaction.php` | 28 |
| `app/Models/MerchantSale.php` | 25 |
| `app/Support/Phone.php` | 24 |

## ملفات تمسّ OTP وغير مذكورة في القائمة (مرشحة للفحص)

| الملف | إشارات |
| --- | ---: |
| `app/Services/Otp/PhoneVerificationCode.php` | 16 |
| `app/Services/Reporting/P2IdentityCommunicationReportService.php` | 4 |
| `app/Services/Messaging/MessagingHealthService.php` | 4 |
| `app/Http/Controllers/Api/V1/RegisterController.php` | 4 |
| `app/Http/Controllers/Api/V1/Auth/MerchantAccountOpeningController.php` | 4 |
| `app/Http/Controllers/Admin/EmailVerificationCenterController.php` | 4 |
| `app/Services/ApprovalService.php` | 3 |
| `app/Http/Controllers/Web/RegistrationController.php` | 3 |
| `app/Services/Reporting/ReportCatalogService.php` | 1 |
| `app/Services/PaymentRequestService.php` | 1 |
| `app/Services/Messaging/Providers/Email/ResendEmailProvider.php` | 1 |
