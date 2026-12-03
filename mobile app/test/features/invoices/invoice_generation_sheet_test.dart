import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get_it/get_it.dart';
import 'package:mocktail/mocktail.dart';
import 'package:water_project/core/theme/app_theme.dart';
import 'package:water_project/features/invoices/data/datasources/invoices_remote_datasource.dart';
import 'package:water_project/features/invoices/data/datasources/references_remote_datasource.dart';
import 'package:water_project/features/invoices/domain/repositories/invoices_repository.dart';
import 'package:water_project/features/invoices/presentation/sheets/generate_invoice_sheets.dart';
import 'package:water_project/features/tariffs/domain/repositories/tariffs_repository.dart';

class MockInvoicesRepository extends Mock implements InvoicesRepository {}

class MockInvoicesRemoteDataSource extends Mock
    implements InvoicesRemoteDataSource {}

class MockReferencesRemoteDataSource extends Mock
    implements ReferencesRemoteDataSource {}

class MockTariffsRepository extends Mock implements TariffsRepository {}

void main() {
  setUp(() async => GetIt.I.reset());
  tearDown(() async => GetIt.I.reset());
  for (final dark in [false, true]) {
    testWidgets(
      'meter invoice sheet renders automatic-only notice without side effects and dismisses (dark: $dark)',
      (tester) async {
        final invRepo = MockInvoicesRepository();
        final invSrc = MockInvoicesRemoteDataSource();
        final refs = MockReferencesRemoteDataSource();
        final tariffs = MockTariffsRepository();

        GetIt.I.registerSingleton<InvoicesRepository>(invRepo);
        GetIt.I.registerSingleton<InvoicesRemoteDataSource>(invSrc);
        GetIt.I.registerSingleton<ReferencesRemoteDataSource>(refs);
        GetIt.I.registerSingleton<TariffsRepository>(tariffs);

        await tester.pumpWidget(
          MaterialApp(
            theme: dark ? AppTheme.dark : AppTheme.light,
            home: Builder(
              builder: (context) => ElevatedButton(
                onPressed: () => GenerateMeterInvoiceSheet.show(context),
                child: const Text('Open'),
              ),
            ),
          ),
        );

        await tester.tap(find.text('Open'));
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        expect(find.text('الإصدار اليدوي غير متاح'), findsOneWidget);
        expect(
          find.text(
            'تُصدر الفاتورة تلقائياً من القراءة بعد اعتمادها. '
            'لا يمكن بدء إصدار يدوي من هذه الشاشة.',
          ),
          findsOneWidget,
        );
        expect(find.byType(SwitchListTile), findsNothing);
        verifyNever(() => tariffs.activePrice());
        verifyZeroInteractions(invRepo);
        verifyZeroInteractions(invSrc);
        verifyZeroInteractions(refs);

        await tester.tapAt(const Offset(10, 10));
        await tester.pumpAndSettle();
        expect(find.text('الإصدار اليدوي غير متاح'), findsNothing);
        expect(find.byType(SwitchListTile), findsNothing);
        expect(tester.takeException(), isNull);
      },
    );
  }
}
