import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:water_project/core/database/app_database.dart';
import 'package:water_project/core/error/failures.dart';
import 'package:water_project/core/router/finance_route_names.dart';
import 'package:water_project/core/router/finance_routes.dart';
import 'package:water_project/core/finance/finance_api_client.dart';
import 'package:water_project/core/fouad/api_client.dart';
import 'package:water_project/features/invoices/data/datasources/invoices_remote_datasource.dart';
import 'package:water_project/features/invoices/presentation/pages/invoice_issue_screen.dart';
import 'package:water_project/features/invoices/presentation/pages/invoice_create_edit_screen.dart';
import 'package:water_project/features/invoices/presentation/sheets/generate_invoice_sheets.dart';
import 'package:water_project/features/invoices/data/models/invoice_query.dart';
import 'package:water_project/features/meters/data/models/meter.dart';
import 'package:water_project/features/meters/data/repositories/meters_repository_impl.dart';
import 'package:water_project/features/readings/data/datasources/readings_remote_data_source.dart';
import 'package:water_project/features/subscribers/data/datasources/subscribers_remote_datasource.dart';
import 'package:water_project/features/subscribers/data/repositories/subscribers_repository_impl.dart';
import 'package:water_project/features/subscribers/domain/entities/subscriber.dart';

final RegExp _uuidPattern = RegExp(
  r'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$',
);

void main() {
  test('invoice router has no manual create, edit or generation routes', () {
    final routes = buildFinanceRoutes().whereType<GoRoute>().toList();
    final invoiceRoute = routes.singleWhere(
      (route) => route.path == FinanceRouteNames.invoices,
    );
    final childPaths = invoiceRoute.routes
        .whereType<GoRoute>()
        .map((route) => route.path)
        .toSet();

    expect(childPaths, contains(':id'));
    expect(childPaths, isNot(contains('create')));
    expect(childPaths, isNot(contains('generate/:engine')));
    expect(childPaths, isNot(contains(':id/edit')));
    expect(
      routes.any((route) => route.path == FinanceRouteNames.invoiceIssue),
      isTrue,
    );
  });

  testWidgets('legacy invoice issue route only explains automatic issuance', (
    tester,
  ) async {
    await tester.pumpWidget(
      const MaterialApp(home: InvoiceIssueScreen()),
    );

    expect(find.text('الإصدار اليدوي غير متاح'), findsOneWidget);
    expect(find.text('فاتورة يدوية'), findsNothing);
  });

  testWidgets('legacy invoice create/edit screen is read-only', (
    tester,
  ) async {
    await tester.pumpWidget(
      const MaterialApp(home: InvoiceCreateEditScreen()),
    );

    expect(find.text('إنشاء وتعديل الفواتير اليدوي غير متاح'), findsOneWidget);
    expect(find.byType(TextFormField), findsNothing);
  });

  testWidgets('legacy meter generation sheet is read-only', (
    tester,
  ) async {
    await tester.pumpWidget(
      const MaterialApp(
        home: Scaffold(body: GenerateMeterInvoiceSheet()),
      ),
    );

    expect(find.text('الإصدار اليدوي غير متاح'), findsOneWidget);
  });

  test('meter create and flat replacement match candidate API rules', () async {
    final db = AppDatabase.inMemory();
    addTearDown(db.close);
    final requests = <({String method, String path, Object? data})>[];
    final dio = Dio(BaseOptions(baseUrl: 'https://water.test/api/'));
    dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) {
        requests.add((
          method: options.method,
          path: options.path,
          data: options.data,
        ));
        if (options.method == 'POST' && options.path == 'meters') {
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            statusCode: 201,
            data: <String, dynamic>{
              'meter': <String, dynamic>{
                'id': 51,
                'subscriber_id': 9,
                'unique_code': 'M-051',
                'path_number': 4,
                'status': 'active',
                'initial_reading': '12.50',
                'installed_at': '2026-11-30',
              },
            },
          ));
        }
        if (options.method == 'GET' && options.path == 'meters/62') {
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            data: <String, dynamic>{
              'meter': <String, dynamic>{
                'id': 62,
                'subscriber_id': 14,
                'unique_code': 'OLD-62',
              },
            },
          ));
        }
        if (options.method == 'POST' &&
            (options.path == 'meters/51/replace' ||
                options.path == 'meters/62/replace')) {
          final id = options.path == 'meters/51/replace' ? 52 : 63;
          final body = Map<String, dynamic>.from(options.data as Map);
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            statusCode: 201,
            data: <String, dynamic>{
              'message': 'ok',
              'current_meter': <String, dynamic>{
                'id': id,
                'subscriber_id': body['subscriber_id'],
                'unique_code': body['unique_code'],
                'path_number': body['path_number'],
                'status': body['status'],
                'initial_reading': body['initial_reading'],
                'installed_at': body['installed_at'],
              },
            },
          ));
        }
        return handler.reject(DioException(requestOptions: options));
      },
    ));

    final repo = MetersRepositoryImpl(dio: dio, database: db);
    final created = await repo.saveMeter(const MeterDraft(
      uniqueCode: 'M-051',
      subscriberId: 9,
      pathNumber: 4,
      initialReading: 12.5,
    ));
    expect(created.id, 51);
    final createPayload = Map<String, dynamic>.from(requests.single.data as Map);
    expect(createPayload['subscriber_id'], 9);
    expect(createPayload['unique_code'], 'M-051');
    expect(createPayload['initial_reading'], '12.50');
    expect(createPayload['installed_at'], matches(RegExp(r'^\d{4}-\d{2}-\d{2}$')));
    expect(createPayload['sync_uuid'], matches(_uuidPattern));
    expect(createPayload.containsKey('balance'), isFalse);
    expect(createPayload.containsKey('removed_at'), isFalse);

    final replacedFromCache = await repo.replaceMeter(
      meterId: 51,
      uniqueCode: 'M-052',
      reason: 'استبدال عداد تالف',
      removedAt: '2026-12-01',
      initialReading: 0,
      pathNumber: 4,
    );
    expect(replacedFromCache.id, 52);
    expect(await db.getCachedMeter(51), isNull);
    expect(await db.getCachedMeter(52), isNotNull);

    final replacePayload = Map<String, dynamic>.from(requests.last.data as Map);
    expect(replacePayload['subscriber_id'], 9);
    expect(replacePayload['old_meter_id'], 51);
    expect(replacePayload['unique_code'], 'M-052');
    expect(replacePayload['initial_reading'], '0.00');
    expect(replacePayload['installed_at'], '2026-12-01');
    expect(replacePayload['removed_at'], '2026-12-01');
    expect(replacePayload['status'], 'active');
    expect(replacePayload['sync_uuid'], matches(_uuidPattern));
    expect(replacePayload.containsKey('new_meter'), isFalse);
    expect(replacePayload.containsKey('balance'), isFalse);

    final replacedFromRemote = await repo.replaceMeter(
      meterId: 62,
      uniqueCode: 'M-063',
      reason: 'ترقية عداد ميداني',
      removedAt: '2026-12-01',
      initialReading: 10.75,
    );
    expect(replacedFromRemote.subscriberId, 14);
    expect(
      requests.last.data,
      containsPair('subscriber_id', 14),
    );
  });

  test('subscriber writes keep UUIDs while manual invoice writes fail closed', () async {
    final sentBodies = <String, Map<String, dynamic>>{};
    final dio = Dio(BaseOptions(baseUrl: 'https://water.test/api/'));
    dio.interceptors.add(InterceptorsWrapper(
      onRequest: (options, handler) {
        sentBodies[options.path] = Map<String, dynamic>.from(options.data as Map);
        if (options.path == 'subscribers') {
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            statusCode: 201,
            data: <String, dynamic>{
              'subscriber': <String, dynamic>{'id': 33, 'name': 'Subscriber', 'square_id': 2},
            },
          ));
        }
        if (options.path.contains('invoices')) {
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            statusCode: 201,
            data: <String, dynamic>{
              'invoice': <String, dynamic>{
                'id': 71,
                'subscriber_id': 33,
                'invoice_type': 'meter',
                'bill_number': 'INV-71',
              },
            },
          ));
        }
        if (options.path == 'readings/bulk-invoice') {
          return handler.resolve(Response<dynamic>(
            requestOptions: options,
            data: <String, dynamic>{'invoices_created': 2},
          ));
        }
        return handler.resolve(Response<dynamic>(
          requestOptions: options,
          data: <String, dynamic>{'payment': <String, dynamic>{'receipt_number': 'REC-1'}},
        ));
      },
    ));

    final subscribersRepo = SubscribersRepositoryImpl(
      SubscribersRemoteDatasource(ApiClient(dio: dio)),
    );
    await subscribersRepo.createSubscriber(const Subscriber(id: 0, name: 'Test', squareId: 2));
    expect(sentBodies['subscribers']?['sync_uuid'], matches(_uuidPattern));

    await subscribersRepo.collectPayment(33, amount: 50);
    expect(sentBodies['subscribers/33/collect-payment']?['sync_uuid'], matches(_uuidPattern));

    final invoicesDs = InvoicesRemoteDataSource(FinanceApiClient(dio));
    await expectLater(
      invoicesDs.generateMeter(const GenerateMeterInvoiceRequest(
        subscriberId: 33,
        meterId: 52,
      )),
      throwsA(isA<UnexpectedFailure>()),
    );
    await expectLater(
      invoicesDs.create(<String, dynamic>{'subscriber_id': 33, 'meter_id': 52}),
      throwsA(isA<UnexpectedFailure>()),
    );
    await expectLater(
      invoicesDs.update(71, <String, dynamic>{'total_amount': 1}),
      throwsA(isA<UnexpectedFailure>()),
    );
    await expectLater(
      invoicesDs.recalculate(71),
      throwsA(isA<UnexpectedFailure>()),
    );
    await expectLater(
      invoicesDs.bulkRecalculate([71]),
      throwsA(isA<UnexpectedFailure>()),
    );
    expect(sentBodies.containsKey('invoices/generate-meter'), isFalse);
    expect(sentBodies.containsKey('invoices'), isFalse);
    expect(sentBodies.containsKey('invoices/71'), isFalse);

    await invoicesDs.cancel(71, 'فاتورة مكررة عن طريق الخطأ');
    expect(sentBodies['invoices/71/cancel']?['operation_uuid'], matches(_uuidPattern));

    final readingsDs = ReadingsRemoteDataSource(dio);
    await expectLater(
      readingsDs.bulkIssueInvoices([101, 102]),
      throwsA(isA<UnexpectedFailure>()),
    );
    expect(sentBodies.containsKey('readings/bulk-invoice'), isFalse);
  });
}
