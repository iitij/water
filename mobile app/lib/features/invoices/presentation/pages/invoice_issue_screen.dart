import 'package:flutter/material.dart';

/// Read-only explanation retained for old links; manual issue screens are retired.
class InvoiceIssueScreen extends StatelessWidget {
  const InvoiceIssueScreen({super.key});

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('إصدار الفواتير')),
      body: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 640),
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                Icon(
                  Icons.receipt_long_outlined,
                  size: 52,
                  color: theme.colorScheme.primary,
                ),
                const SizedBox(height: 16),
                Text(
                  'الإصدار اليدوي غير متاح',
                  style: theme.textTheme.titleLarge,
                  textAlign: TextAlign.center,
                ),
                const SizedBox(height: 8),
                Text(
                  'تُصدر فاتورة الاستهلاك تلقائياً من القراءة بعد اعتمادها. '
                  'لا تنشئ فاتورة أو تعدّلها من هذه الشاشة.',
                  style: theme.textTheme.bodyMedium,
                  textAlign: TextAlign.center,
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
