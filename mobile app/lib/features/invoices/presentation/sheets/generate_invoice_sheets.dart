import 'package:flutter/material.dart';

/// Compatibility enum retained for old callers; no manual mode is available.
enum GenerateInvoiceMode { meter, manual }

/// Legacy entrypoint retained as a read-only notice.
Future<GenerateInvoiceMode?> showGenerateInvoicePicker(
  BuildContext context,
) async {
  await showModalBottomSheet<void>(
    context: context,
    showDragHandle: true,
    builder: (_) => const _AutomaticInvoiceOnlyNotice(),
  );
  return null;
}

/// Legacy meter-generation entrypoint retained as a read-only notice.
class GenerateMeterInvoiceSheet extends StatelessWidget {
  const GenerateMeterInvoiceSheet({
    super.key,
    this.preselectedSubscriberId,
  });

  final String? preselectedSubscriberId;

  static Future<void> show(
    BuildContext context, {
    String? preselectedSubscriberId,
  }) {
    return showModalBottomSheet<void>(
      context: context,
      showDragHandle: true,
      useSafeArea: true,
      builder: (_) => const _AutomaticInvoiceOnlyNotice(),
    );
  }

  @override
  Widget build(BuildContext context) =>
      const _AutomaticInvoiceOnlyNotice();
}

class _AutomaticInvoiceOnlyNotice extends StatelessWidget {
  const _AutomaticInvoiceOnlyNotice();

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.all(24),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: <Widget>[
            Icon(
              Icons.lock_outline_rounded,
              size: 44,
              color: theme.colorScheme.primary,
            ),
            const SizedBox(height: 12),
            Text(
              'الإصدار اليدوي غير متاح',
              style: theme.textTheme.titleLarge,
              textAlign: TextAlign.center,
            ),
            const SizedBox(height: 8),
            Text(
              'تُصدر الفاتورة تلقائياً من القراءة بعد اعتمادها. '
              'لا يمكن بدء إصدار يدوي من هذه الشاشة.',
              style: theme.textTheme.bodyMedium,
              textAlign: TextAlign.center,
            ),
          ],
        ),
      ),
    );
  }
}
