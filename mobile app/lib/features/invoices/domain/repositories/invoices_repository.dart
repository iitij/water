import '../../../../core/finance/finance_search.dart';
import '../../data/models/invoice_model.dart';
import '../../data/models/invoice_query.dart';

/// عقد مستودع الفواتير — يعزّل الكيوبتات عن الشبكة ويترك مجالاً لطبقة الكاش
/// المحلية (Drift) يضيفها Dev 2 لاحقاً دون تعديل الواجهات.
abstract interface class InvoicesRepository {
  Future<List<InvoiceModel>> list(InvoiceQuery query);
  Future<List<InvoiceModel>> collectorList({
    FinanceSearchQuery search,
    int? squareId,
  });

  Future<List<BillingPeriodOption>> billingPeriods();
  Future<InvoiceModel> byId(int id);

  @Deprecated('Manual invoice issuance is disabled; use reading approval.')
  Future<InvoiceModel> createManual(Map<String, dynamic> payload);

  @Deprecated('Invoice edits are disabled; preserve the issued document.')
  Future<InvoiceModel> update(int id, Map<String, dynamic> payload);

  @Deprecated('Invoices are issued automatically from readings.')
  Future<InvoiceModel> generateMeter(GenerateMeterInvoiceRequest request);

  Future<void> delete(int id);
  Future<void> forceDelete(int id);
  Future<BulkActionResult> bulkDelete(List<int> ids);
  Future<void> restore(int id);
  Future<BulkActionResult> bulkRestore(List<int> ids);
  Future<BulkActionResult> bulkForceDelete(List<int> ids);

  @Deprecated('Manual invoice recalculation is disabled.')
  Future<InvoiceModel> recalculate(int id);

  @Deprecated('Bulk invoice recalculation is disabled.')
  Future<BulkActionResult> bulkRecalculate(List<int> ids);

  /// مسارات الملفات (PDF/واتساب) تُمرَّر كما هي إلى خدمات النواة.
  String pdfPath(int id);
  String whatsappLinkPath(int id);
  String sendWhatsappPath(int id);
  String printFallbackPath(int id);
}
