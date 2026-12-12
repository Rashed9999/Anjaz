import 'package:amial_pay/theme/amial_colors.dart';
import 'package:flutter/material.dart';
import 'package:url_launcher/url_launcher.dart';

/// AMIAL-OPERATIONAL-CONFIG-001 — شاشة التحديث الإجباري المحكومة من لوحة الإدارة.
class AmialForceUpdateScreen extends StatelessWidget {
  final String currentVersion;
  final String requiredVersion;
  final String updateUrl;

  const AmialForceUpdateScreen({
    super.key,
    required this.currentVersion,
    required this.requiredVersion,
    required this.updateUrl,
  });

  Future<void> _openUpdate(BuildContext context) async {
    final uri = Uri.tryParse(updateUrl.trim());
    if (uri != null) {
      final ok = await launchUrl(uri, mode: LaunchMode.externalApplication);
      if (ok) return;
    }
    if (!context.mounted) return;
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text('افتح الرابط لتحديث التطبيق: $updateUrl'),
        backgroundColor: AmialColors.red,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: false,
      child: Scaffold(
        backgroundColor: AmialColors.background,
        body: SafeArea(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisAlignment: MainAxisAlignment.center,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Center(
                  child: Container(
                    width: 88,
                    height: 88,
                    decoration: BoxDecoration(
                      color: AmialColors.primary.withValues(alpha: 0.1),
                      shape: BoxShape.circle,
                    ),
                    child: const Icon(
                      Icons.system_update_rounded,
                      size: 46,
                      color: AmialColors.primary,
                    ),
                  ),
                ),
                const SizedBox(height: 24),
                const Text(
                  'تحديث مطلوب لتطبيق أميال باي',
                  textAlign: TextAlign.center,
                  style: TextStyle(
                    fontSize: 21,
                    fontWeight: FontWeight.w900,
                    color: AmialColors.textPrimary,
                  ),
                ),
                const SizedBox(height: 12),
                Text(
                  'لحماية معاملاتك المالية وضمان توافق جميع الخدمات، يلزم التحديث إلى الإصدار $requiredVersion أو أحدث (إصدارك الحالي: $currentVersion).',
                  textAlign: TextAlign.center,
                  style: const TextStyle(
                    fontSize: 14,
                    height: 1.6,
                    color: AmialColors.textSecondary,
                  ),
                ),
                const SizedBox(height: 28),
                FilledButton.icon(
                  key: const Key('amial-force-update-button'),
                  onPressed: () => _openUpdate(context),
                  icon: const Icon(Icons.download_rounded),
                  label: const Text('تحديث التطبيق الآن'),
                  style: FilledButton.styleFrom(
                    backgroundColor: AmialColors.primary,
                    minimumSize: const Size.fromHeight(52),
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(14),
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
