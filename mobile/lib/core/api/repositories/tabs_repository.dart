import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../auth/auth_session.dart';
import '../api_client.dart';
import '../../../shared/models/sale.dart';

double _n(Object? v) => (v as num?)?.toDouble() ?? 0;

class TabLine {
  TabLine.fromJson(Map<String, dynamic> json)
    : id = json['id'] as int,
      name = json['name'] as String,
      qty = _n(json['qty']),
      unitPrice = _n(json['unit_price']),
      total = _n(json['line_total']),
      addedAt = DateTime.parse(json['added_at'] as String),
      voided = json['voided'] as bool? ?? false,
      voidReason = json['void_reason'] as String?;

  final int id;
  final String name;
  final double qty;
  final double unitPrice;
  final double total;
  final DateTime addedAt;
  final bool voided;
  final String? voidReason;
}

/// A bar tab: rounds for a table or a customer, paid at the end.
class BarTab {
  BarTab.fromJson(Map<String, dynamic> json)
    : id = json['id'] as int,
      label = json['label'] as String,
      openedAt = DateTime.parse(json['opened_at'] as String),
      openedBy = json['opened_by'] as String?,
      total = _n(json['total']),
      lines = (json['items'] as List<dynamic>? ?? const [])
          .map((e) => TabLine.fromJson(e as Map<String, dynamic>))
          .toList();

  final int id;
  final String label;
  final DateTime openedAt;
  final String? openedBy;
  final double total;
  final List<TabLine> lines;

  int get drinks =>
      lines.where((l) => !l.voided).fold(0, (sum, l) => sum + l.qty.round());
}

class TabsRepository {
  TabsRepository(this._api);

  final ApiClient _api;

  Future<List<BarTab>> open({int? storeId}) async {
    final body = await _api.get('/tabs', query: {'store_id': ?storeId});
    return (body['data'] as List<dynamic>)
        .map((e) => BarTab.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<BarTab> start(String label, {int? storeId}) async => BarTab.fromJson(
    await _api.post('/tabs', data: {'label': label, 'store_id': ?storeId}),
  );

  Future<BarTab> add(int tabId, List<SaleLine> lines) async => BarTab.fromJson(
    await _api.post(
      '/tabs/$tabId/items',
      data: {'lines': lines.map((l) => l.toJson()).toList()},
    ),
  );

  Future<BarTab> removeLine(
    int tabId,
    int lineId, {
    required String reason,
  }) async => BarTab.fromJson(
    await _api.post(
      '/tabs/$tabId/items/$lineId/void',
      data: {'reason': reason},
    ),
  );

  /// Pays the tab; returns the sale (id, total, customer_account).
  Future<Map<String, dynamic>> close(
    int tabId, {
    required String paymentMethod,
    int? customerId,
    double discount = 0,
    String? discountNote,
  }) async {
    final body = await _api.post(
      '/tabs/$tabId/close',
      data: {
        'payment_method': paymentMethod,
        'customer_id': ?customerId,
        if (discount > 0) 'discount': discount,
        if (discount > 0) 'discount_note': discountNote,
      },
    );
    return body;
  }

  Future<void> cancel(int tabId, {required String reason}) =>
      _api.post('/tabs/$tabId/cancel', data: {'reason': reason});
}

final tabsRepositoryProvider = Provider<TabsRepository>(
  (ref) => TabsRepository(ref.watch(apiClientProvider)),
);
