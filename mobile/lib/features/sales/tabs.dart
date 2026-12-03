import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api/api_exception.dart';
import '../../core/api/repositories/customers_repository.dart';
import '../../core/api/repositories/tabs_repository.dart';
import '../../core/theme/app_colors.dart';
import '../../shared/formatters/currency_formatter.dart';
import '../../shared/formatters/date_formatter.dart';
import '../../shared/models/customer.dart';
import '../../shared/models/sale.dart';
import '../../shared/widgets/reason_dialog.dart';
import 'sale_complete.dart';
import 'sell_screen.dart' show CustomerSearchSheet;

String _message(Object e) =>
    e is ApiException ? e.message : 'Something went wrong.';

/// Puts the order on a tab: an open one, or a new one named here. Returns
/// true once the round is on the tab (and off the shelf).
Future<bool> addOrderToTab(
  BuildContext context,
  WidgetRef ref,
  List<SaleLine> lines, {
  int? storeId,
}) async {
  final repo = ref.read(tabsRepositoryProvider);
  final tabs = await repo.open(storeId: storeId).catchError((_) => <BarTab>[]);
  if (!context.mounted) return false;
  final name = TextEditingController();
  final choice = await showDialog<Object>(
    context: context,
    builder: (context) => AlertDialog(
      title: const Text('Add to a tab'),
      content: SizedBox(
        width: 380,
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (tabs.isNotEmpty)
              ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 260),
                child: ListView(
                  shrinkWrap: true,
                  children: [
                    for (final t in tabs)
                      ListTile(
                        contentPadding: EdgeInsets.zero,
                        leading: const Icon(Icons.receipt_long),
                        title: Text(t.label),
                        subtitle: Text(
                          '${t.drinks} items · since ${DateFormatter.time(t.openedAt)}',
                        ),
                        trailing: Text(CurrencyFormatter.format(t.total)),
                        onTap: () => Navigator.pop(context, t),
                      ),
                  ],
                ),
              ),
            const SizedBox(height: 8),
            TextField(
              controller: name,
              autofocus: tabs.isEmpty,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(
                labelText: 'New tab: table or name',
                hintText: 'e.g. Table 4, John',
              ),
              onSubmitted: (v) => Navigator.pop(context, v.trim()),
            ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('Cancel'),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, name.text.trim()),
          child: const Text('Open new tab'),
        ),
      ],
    ),
  );
  name.dispose();
  if (choice == null || (choice is String && choice.isEmpty)) return false;
  try {
    final tab = choice is BarTab
        ? choice
        : await repo.start(choice as String, storeId: storeId);
    final updated = await repo.add(tab.id, lines);
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            'Added to ${updated.label}: ${CurrencyFormatter.format(updated.total)} so far.',
          ),
        ),
      );
    }
    return true;
  } catch (e) {
    if (context.mounted) {
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(_message(e))));
    }
    return false;
  }
}

/// The branch's open tabs; tap one to see its rounds, take a line off or
/// close it with payment.
Future<void> showTabs(BuildContext context, {int? storeId}) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    showDragHandle: true,
    builder: (_) => _TabsSheet(storeId: storeId),
  );
}

class _TabsSheet extends ConsumerStatefulWidget {
  const _TabsSheet({this.storeId});

  final int? storeId;

  @override
  ConsumerState<_TabsSheet> createState() => _TabsSheetState();
}

class _TabsSheetState extends ConsumerState<_TabsSheet> {
  List<BarTab>? _tabs;
  BarTab? _open;
  String? _error;
  bool _busy = false;

  TabsRepository get _repo => ref.read(tabsRepositoryProvider);

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final tabs = await _repo.open(storeId: widget.storeId);
      if (!mounted) return;
      setState(() {
        _tabs = tabs;
        _error = null;
        if (_open != null) {
          _open = tabs.where((t) => t.id == _open!.id).firstOrNull;
        }
      });
    } catch (e) {
      if (mounted) setState(() => _error = _message(e));
    }
  }

  void _toast(String text) =>
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));

  Future<void> _removeLine(BarTab tab, TabLine line) async {
    final reason = await askReason(
      context,
      'Take ${line.qty.toStringAsFixed(0)} ${line.name} off ${tab.label}?',
      message: 'It goes back on the shelf.',
      confirmLabel: 'Take off',
      destructive: true,
    );
    if (reason == null) return;
    setState(() => _busy = true);
    try {
      final updated = await _repo.removeLine(tab.id, line.id, reason: reason);
      if (mounted) setState(() => _open = updated);
      await _load();
    } catch (e) {
      _toast(_message(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _cancel(BarTab tab) async {
    final reason = await askReason(
      context,
      'Cancel the tab ${tab.label}?',
      message: 'Everything on it goes back on the shelf. Nothing is charged.',
      confirmLabel: 'Cancel tab',
      destructive: true,
    );
    if (reason == null) return;
    setState(() => _busy = true);
    try {
      await _repo.cancel(tab.id, reason: reason);
      if (mounted) setState(() => _open = null);
      _toast('${tab.label} cancelled.');
      await _load();
    } catch (e) {
      _toast(_message(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _pay(BarTab tab) async {
    final paid = await showModalBottomSheet<Map<String, dynamic>>(
      context: context,
      isScrollControlled: true,
      builder: (_) => _PaySheet(tab: tab, storeId: widget.storeId),
    );
    if (paid == null || !mounted) return;
    Navigator.pop(context);
    String? warning;
    var blocked = false;
    final account = paid['customer_account'];
    if (account is Map<String, dynamic>) {
      final standing = AccountStanding.fromJson(account);
      warning = standing.warning;
      blocked = standing.isBlocked;
    }
    showSaleComplete(
      context,
      saleId: paid['id'] as int?,
      total: double.parse(paid['total'].toString()),
      warning: warning,
      blocked: blocked,
    );
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tabs = _tabs;
    final open = _open;
    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.8,
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: open != null
            ? _detail(theme, open)
            : Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text('Open tabs', style: theme.textTheme.headlineSmall),
                  const SizedBox(height: 8),
                  if (_error != null) Text(_error!),
                  if (tabs == null && _error == null)
                    const Expanded(
                      child: Center(child: CircularProgressIndicator()),
                    ),
                  if (tabs != null && tabs.isEmpty)
                    const Expanded(
                      child: Center(
                        child: Text(
                          'No open tabs. On the order, tap "Add to tab" '
                          'to start one.',
                          textAlign: TextAlign.center,
                        ),
                      ),
                    ),
                  if (tabs != null && tabs.isNotEmpty)
                    Expanded(
                      child: ListView(
                        children: [
                          for (final t in tabs)
                            Card(
                              child: ListTile(
                                leading: const CircleAvatar(
                                  backgroundColor: AppColors.gold,
                                  child: Icon(
                                    Icons.local_bar,
                                    color: AppColors.charcoal,
                                  ),
                                ),
                                title: Text(
                                  t.label,
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                                subtitle: Text(
                                  '${t.drinks} items · open since ${DateFormatter.time(t.openedAt)}',
                                ),
                                trailing: Text(
                                  CurrencyFormatter.format(t.total),
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w800,
                                    fontSize: 16,
                                  ),
                                ),
                                onTap: () => setState(() => _open = t),
                              ),
                            ),
                        ],
                      ),
                    ),
                ],
              ),
      ),
    );
  }

  Widget _detail(ThemeData theme, BarTab tab) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            IconButton(
              tooltip: 'All tabs',
              icon: const Icon(Icons.arrow_back),
              onPressed: () => setState(() => _open = null),
            ),
            Expanded(
              child: Text(tab.label, style: theme.textTheme.headlineSmall),
            ),
          ],
        ),
        Text(
          'Opened ${DateFormatter.time(tab.openedAt)}'
          '${tab.openedBy == null ? '' : ' by ${tab.openedBy}'}',
          style: theme.textTheme.bodySmall,
        ),
        const SizedBox(height: 8),
        Expanded(
          child: ListView(
            children: [
              for (final l in tab.lines)
                ListTile(
                  dense: true,
                  contentPadding: EdgeInsets.zero,
                  title: Text(
                    '${l.qty.toStringAsFixed(0)} × ${l.name}',
                    style: TextStyle(
                      decoration: l.voided ? TextDecoration.lineThrough : null,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                  subtitle: Text(
                    l.voided
                        ? 'Taken off: ${l.voidReason ?? ''}'
                        : '${DateFormatter.time(l.addedAt)} · ${CurrencyFormatter.format(l.unitPrice)} each',
                  ),
                  trailing: l.voided
                      ? null
                      : Row(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            Text(CurrencyFormatter.format(l.total)),
                            IconButton(
                              tooltip: 'Take ${l.name} off',
                              icon: const Icon(
                                Icons.close,
                                color: AppColors.danger,
                              ),
                              onPressed: _busy
                                  ? null
                                  : () => _removeLine(tab, l),
                            ),
                          ],
                        ),
                ),
            ],
          ),
        ),
        const Divider(),
        Row(
          children: [
            Text('Total', style: theme.textTheme.titleLarge),
            const Spacer(),
            Text(
              CurrencyFormatter.format(tab.total),
              style: theme.textTheme.headlineSmall?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
          ],
        ),
        const SizedBox(height: 10),
        SizedBox(
          height: 54,
          child: FilledButton(
            onPressed: _busy || tab.total <= 0 ? null : () => _pay(tab),
            child: const Text(
              'Close & pay',
              style: TextStyle(fontSize: 17, fontWeight: FontWeight.w800),
            ),
          ),
        ),
        TextButton(
          onPressed: _busy ? null : () => _cancel(tab),
          child: const Text('Cancel tab'),
        ),
      ],
    );
  }
}

const _methods = {
  'cash': 'Cash',
  'momo': 'MoMo',
  'airtel': 'Airtel',
  'account': 'Account',
  'lpo': 'LPO',
};

class _PaySheet extends ConsumerStatefulWidget {
  const _PaySheet({required this.tab, this.storeId});

  final BarTab tab;
  final int? storeId;

  @override
  ConsumerState<_PaySheet> createState() => _PaySheetState();
}

class _PaySheetState extends ConsumerState<_PaySheet> {
  String _method = 'cash';
  Customer? _customer;
  bool _busy = false;
  String? _error;

  bool get _needsCustomer => _method == 'account' || _method == 'lpo';

  Future<void> _pickCustomer() async {
    final customer = await showModalBottomSheet<Customer>(
      context: context,
      isScrollControlled: true,
      builder: (_) => CustomerSearchSheet(
        storeId: widget.storeId,
        lpoOnly: _method == 'lpo',
      ),
    );
    if (customer != null && mounted) {
      setState(() {
        _customer = customer;
        if (customer.isLpo) _method = 'lpo';
      });
    }
  }

  Future<void> _pay() async {
    if (_needsCustomer && _customer == null) {
      setState(() => _error = 'Choose who to charge it to.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final sale = await ref
          .read(tabsRepositoryProvider)
          .close(
            widget.tab.id,
            paymentMethod: _method,
            customerId: _needsCustomer ? _customer!.id : null,
          );
      if (mounted) Navigator.pop(context, sale);
    } catch (e) {
      if (mounted) {
        setState(() {
          _busy = false;
          _error = _message(e);
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    // Keeps the customers repository warm for the search sheet.
    ref.watch(customersRepositoryProvider);
    return SafeArea(
      child: Padding(
        padding: EdgeInsets.fromLTRB(
          20,
          20,
          20,
          MediaQuery.viewInsetsOf(context).bottom + 16,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'Pay ${widget.tab.label}',
              style: theme.textTheme.headlineSmall,
            ),
            Text(
              CurrencyFormatter.format(widget.tab.total),
              style: theme.textTheme.headlineMedium?.copyWith(
                fontWeight: FontWeight.w800,
              ),
            ),
            const SizedBox(height: 12),
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final e in _methods.entries)
                  ChoiceChip(
                    label: Text(e.value),
                    selected: _method == e.key,
                    showCheckmark: false,
                    onSelected: (_) => setState(() {
                      _method = e.key;
                      if (_customer != null &&
                          (e.key == 'lpo') != _customer!.isLpo) {
                        _customer = null;
                      }
                    }),
                  ),
              ],
            ),
            if (_needsCustomer) ...[
              const SizedBox(height: 8),
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: const Icon(Icons.person_search),
                title: Text(
                  _customer?.name ??
                      (_method == 'lpo'
                          ? 'Select the LPO customer'
                          : 'Select customer'),
                ),
                trailing: const Icon(Icons.chevron_right),
                onTap: _pickCustomer,
              ),
            ],
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  _error!,
                  style: const TextStyle(color: AppColors.danger),
                ),
              ),
            const SizedBox(height: 16),
            SizedBox(
              height: 54,
              child: FilledButton(
                onPressed: _busy ? null : _pay,
                child: _busy
                    ? const SizedBox(
                        height: 20,
                        width: 20,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Text(
                        'Take payment',
                        style: TextStyle(
                          fontSize: 17,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
