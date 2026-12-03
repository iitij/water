import 'package:flutter/material.dart';

import '../../data/models/invoice_model.dart';

/// Compatibility screen for old links. Invoice creation and editing are retired.
class InvoiceCreateEditScreen extends StatelessWidget {
  const InvoiceCreateEditScreen({super.key, this.invoice});

  final InvoiceModel? invoice;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final editing = invoice != null;
    return Scaffold(
      appBar: AppBar(
        title: Text(editing ? 'تعديل فاتورة' : 'إصدار فاتورة'),
      ),
      body: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 640),
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: <Widget>[
                Icon(
                  Icons.lock_outline_rounded,
                  size: 52,
                  color: theme.colorScheme.primary,
                ),
                const SizedBox(height: 16),
                Text(
                  'إنشاء وتعديل الفواتير اليدوي غير متاح',
                  style: theme.textTheme.titleLarge,
                  textAlign: TextAlign.center,
                ),
                const SizedBox(height: 8),
                Text(
                  'تُنشأ فاتورة الاستهلاك تلقائياً من القراءة المعتمدة، '
                  'وتظل المستندات المالية الصادرة غير قابلة للتعديل اليدوي.',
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
