import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api/api_exception.dart';
import '../../core/api/repositories/hotel_repository.dart';
import '../../core/theme/app_colors.dart';
import '../../shared/formatters/currency_formatter.dart';
import '../../shared/formatters/date_formatter.dart';
import '../../shared/widgets/reason_dialog.dart';

String _message(Object e) =>
    e is ApiException ? e.message : 'Something went wrong.';

const _methods = {
  'cash': 'Cash',
  'momo': 'MoMo',
  'airtel': 'Airtel',
  'card': 'Card',
  'bank': 'Bank',
};

const _statusColors = {
  'free': Color(0xFF3F8A5B),
  'arriving': Color(0xFF3563C9),
  'occupied': AppColors.gold,
};

const _statusLabels = {
  'free': 'Free',
  'arriving': 'Arriving',
  'occupied': 'Occupied',
};

DateTime _today() {
  final n = DateTime.now();
  return DateTime(n.year, n.month, n.day);
}

/// The hotel front desk of one branch: today's numbers, every room at a
/// glance (free, arriving, occupied), bookings and each guest's folio.
class FrontDeskScreen extends ConsumerStatefulWidget {
  const FrontDeskScreen({super.key, this.storeId, this.canManage = false});

  /// The owner's chosen branch; null for staff (their own branch).
  final int? storeId;

  /// The owner or manager: adds rooms and changes rates.
  final bool canManage;

  @override
  ConsumerState<FrontDeskScreen> createState() => _FrontDeskScreenState();
}

class _FrontDeskScreenState extends ConsumerState<FrontDeskScreen> {
  List<RoomState>? _rooms;
  HotelSummary? _summary;
  String? _error;

  HotelRepository get _repo => ref.read(hotelRepositoryProvider);

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final results = await Future.wait([
        _repo.board(storeId: widget.storeId),
        _repo.summary(storeId: widget.storeId),
      ]);
      if (!mounted) return;
      setState(() {
        _rooms = results[0] as List<RoomState>;
        _summary = results[1] as HotelSummary;
        _error = null;
      });
    } catch (e) {
      if (mounted) setState(() => _error = _message(e));
    }
  }

  Future<void> _newBooking([RoomState? room]) async {
    final rooms = _rooms ?? const [];
    if (rooms.isEmpty) return;
    final folio = await showModalBottomSheet<Folio>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => _BookingSheet(rooms: rooms, room: room),
    );
    await _load();
    if (folio != null && mounted) await _openFolio(folio.id);
  }

  Future<void> _openFolio(int bookingId) async {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (_) => FolioSheet(bookingId: bookingId),
    );
    await _load();
  }

  Future<void> _manageRooms() async {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (_) =>
          _RoomsSheet(rooms: _rooms ?? const [], storeId: widget.storeId),
    );
    await _load();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final rooms = _rooms;
    final summary = _summary;
    return Scaffold(
      backgroundColor: Colors.transparent,
      floatingActionButton: rooms == null || rooms.isEmpty
          ? null
          : FloatingActionButton.extended(
              onPressed: () => _newBooking(),
              icon: const Icon(Icons.add),
              label: const Text('New booking'),
            ),
      body: RefreshIndicator(
        onRefresh: _load,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(16, 12, 16, 96),
          children: [
            if (_error != null)
              Padding(padding: const EdgeInsets.all(16), child: Text(_error!)),
            if (rooms == null && _error == null)
              const Padding(
                padding: EdgeInsets.all(48),
                child: Center(child: CircularProgressIndicator()),
              ),
            if (summary != null) _SummaryStrip(summary: summary),
            if (rooms != null) ...[
              const SizedBox(height: 16),
              Row(
                children: [
                  Expanded(
                    child: Text('Rooms', style: theme.textTheme.titleLarge),
                  ),
                  if (widget.canManage)
                    TextButton.icon(
                      onPressed: _manageRooms,
                      icon: const Icon(Icons.tune),
                      label: const Text('Rooms & rates'),
                    ),
                ],
              ),
              if (rooms.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 24),
                  child: Text(
                    widget.canManage
                        ? 'No rooms yet. Tap "Rooms & rates" to add them.'
                        : 'No rooms yet. The manager adds them.',
                  ),
                ),
              const SizedBox(height: 8),
              GridView.count(
                crossAxisCount: MediaQuery.sizeOf(context).width > 700 ? 4 : 2,
                shrinkWrap: true,
                physics: const NeverScrollableScrollPhysics(),
                mainAxisSpacing: 12,
                crossAxisSpacing: 12,
                childAspectRatio: 1.15,
                children: [
                  for (final r in rooms)
                    _RoomTile(
                      room: r,
                      onTap: () => r.booking == null
                          ? _newBooking(r)
                          : _openFolio(r.booking!.id),
                    ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _SummaryStrip extends StatelessWidget {
  const _SummaryStrip({required this.summary});

  final HotelSummary summary;

  @override
  Widget build(BuildContext context) {
    Widget stat(String label, String value) => Expanded(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            label,
            style: const TextStyle(fontSize: 12, color: AppColors.creamDark),
          ),
          FittedBox(
            fit: BoxFit.scaleDown,
            alignment: Alignment.centerLeft,
            child: Text(
              value,
              style: const TextStyle(
                color: AppColors.cream,
                fontSize: 20,
                fontWeight: FontWeight.w800,
              ),
            ),
          ),
        ],
      ),
    );
    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: AppColors.charcoal,
        borderRadius: BorderRadius.circular(18),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            'TODAY · ${summary.occupancyPct}% OCCUPIED',
            style: const TextStyle(
              color: AppColors.gold,
              fontWeight: FontWeight.w700,
              letterSpacing: 1,
              fontSize: 12,
            ),
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              stat('In house', '${summary.occupied} / ${summary.rooms}'),
              stat('Arriving', '${summary.arrivals}'),
              stat('Leaving', '${summary.departures}'),
            ],
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              stat(
                'Collected today',
                CurrencyFormatter.format(summary.collected),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _RoomTile extends StatelessWidget {
  const _RoomTile({required this.room, required this.onTap});

  final RoomState room;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final color = _statusColors[room.status] ?? Colors.grey;
    final b = room.booking;
    return Semantics(
      button: true,
      label:
          'Room ${room.number}, ${_statusLabels[room.status]}'
          '${b == null ? '' : ', ${b.guestName}'}',
      excludeSemantics: true,
      child: Material(
        color: color.withValues(alpha: 0.12),
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(18),
          side: BorderSide(color: color, width: 1.5),
        ),
        child: InkWell(
          borderRadius: BorderRadius.circular(18),
          onTap: onTap,
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Text(
                      room.number,
                      style: const TextStyle(
                        fontSize: 26,
                        fontWeight: FontWeight.w900,
                      ),
                    ),
                    const Spacer(),
                    Container(
                      padding: const EdgeInsets.symmetric(
                        horizontal: 8,
                        vertical: 2,
                      ),
                      decoration: BoxDecoration(
                        color: color,
                        borderRadius: BorderRadius.circular(8),
                      ),
                      child: Text(
                        _statusLabels[room.status] ?? room.status,
                        style: TextStyle(
                          fontSize: 11,
                          fontWeight: FontWeight.w800,
                          color: room.status == 'occupied'
                              ? AppColors.charcoal
                              : Colors.white,
                        ),
                      ),
                    ),
                  ],
                ),
                Text(
                  '${room.type} · ${CurrencyFormatter.format(room.rate)}',
                  style: const TextStyle(fontSize: 12),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
                const Spacer(),
                if (b != null) ...[
                  Text(
                    b.guestName,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontWeight: FontWeight.w800),
                  ),
                  Text(
                    'Until ${DateFormatter.date(b.checkOut)}',
                    style: const TextStyle(fontSize: 12),
                  ),
                ] else
                  Text(
                    room.next == null
                        ? 'Tap to book'
                        : 'Next: ${room.next!.guestName}, ${DateFormatter.date(room.next!.checkIn)}',
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(fontSize: 12),
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// A reservation, or a walk-in checked in now.
class _BookingSheet extends ConsumerStatefulWidget {
  const _BookingSheet({required this.rooms, this.room});

  final List<RoomState> rooms;
  final RoomState? room;

  @override
  ConsumerState<_BookingSheet> createState() => _BookingSheetState();
}

class _BookingSheetState extends ConsumerState<_BookingSheet> {
  late RoomState _room = widget.room ?? widget.rooms.first;
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _idNumber = TextEditingController();
  late final _rate = TextEditingController(text: _room.rate.toStringAsFixed(0));
  final _deposit = TextEditingController();
  DateTime _checkIn = _today();
  int _nights = 1;
  bool _walkIn = true;
  String _depositMethod = 'cash';
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    for (final c in [_name, _phone, _idNumber, _rate, _deposit]) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _pickDate() async {
    final picked = await showDatePicker(
      context: context,
      initialDate: _checkIn,
      firstDate: _today(),
      lastDate: _today().add(const Duration(days: 365)),
    );
    if (picked != null) {
      setState(() {
        _checkIn = picked;
        if (picked != _today()) _walkIn = false;
      });
    }
  }

  Future<void> _save() async {
    if (_name.text.trim().isEmpty) {
      setState(() => _error = "Enter the guest's name.");
      return;
    }
    final rate = double.tryParse(_rate.text);
    final deposit = double.tryParse(_deposit.text);
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final folio = await ref
          .read(hotelRepositoryProvider)
          .book(
            roomId: _room.id,
            guestName: _name.text.trim(),
            guestPhone: _phone.text.trim().isEmpty ? null : _phone.text.trim(),
            guestIdNumber: _idNumber.text.trim().isEmpty
                ? null
                : _idNumber.text.trim(),
            checkIn: _checkIn,
            checkOut: _checkIn.add(Duration(days: _nights)),
            rate: rate,
            deposit: deposit != null && deposit > 0 ? deposit : null,
            depositMethod: deposit != null && deposit > 0
                ? _depositMethod
                : null,
            checkInNow: _walkIn && _checkIn == _today(),
          );
      if (mounted) Navigator.pop(context, folio);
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
    final rate = double.tryParse(_rate.text) ?? 0;
    final isToday = _checkIn == _today();
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 20, 20, 20),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              'New booking',
              style: Theme.of(context).textTheme.headlineSmall,
            ),
            const SizedBox(height: 12),
            DropdownButtonFormField<RoomState>(
              initialValue: _room,
              decoration: const InputDecoration(labelText: 'Room'),
              items: [
                for (final r in widget.rooms)
                  DropdownMenuItem(
                    value: r,
                    child: Text(
                      'Room ${r.number} · ${r.type} · ${CurrencyFormatter.format(r.rate)}',
                    ),
                  ),
              ],
              onChanged: (r) => setState(() {
                _room = r ?? _room;
                _rate.text = _room.rate.toStringAsFixed(0);
              }),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _name,
              textCapitalization: TextCapitalization.words,
              decoration: const InputDecoration(labelText: 'Guest name'),
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _phone,
                    keyboardType: TextInputType.phone,
                    decoration: const InputDecoration(labelText: 'Phone'),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _idNumber,
                    decoration: const InputDecoration(
                      labelText: 'ID / passport (optional)',
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                Expanded(
                  child: OutlinedButton.icon(
                    onPressed: _pickDate,
                    icon: const Icon(Icons.event),
                    label: Text(
                      isToday ? 'Today' : DateFormatter.date(_checkIn),
                    ),
                  ),
                ),
                const SizedBox(width: 12),
                IconButton.filledTonal(
                  tooltip: 'One night fewer',
                  onPressed: _nights > 1
                      ? () => setState(() => _nights--)
                      : null,
                  icon: const Icon(Icons.remove),
                ),
                Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 8),
                  child: Text(
                    '$_nights ${_nights == 1 ? 'night' : 'nights'}',
                    style: const TextStyle(fontWeight: FontWeight.w800),
                  ),
                ),
                IconButton.filledTonal(
                  tooltip: 'One night more',
                  onPressed: () => setState(() => _nights++),
                  icon: const Icon(Icons.add),
                ),
              ],
            ),
            Padding(
              padding: const EdgeInsets.only(top: 4),
              child: Text(
                'Leaves ${DateFormatter.date(_checkIn.add(Duration(days: _nights)))}',
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _rate,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              onChanged: (_) => setState(() {}),
              decoration: InputDecoration(
                labelText: 'Rate a night',
                prefixText: 'UGX ',
                helperText: 'Stay: ${CurrencyFormatter.format(rate * _nights)}',
              ),
            ),
            if (isToday)
              SwitchListTile(
                contentPadding: EdgeInsets.zero,
                title: const Text('Check in now (walk-in)'),
                value: _walkIn,
                onChanged: (v) => setState(() => _walkIn = v),
              ),
            const SizedBox(height: 4),
            TextField(
              controller: _deposit,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: const InputDecoration(
                labelText: 'Deposit paid now (optional)',
                prefixText: 'UGX ',
              ),
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              children: [
                for (final e in _methods.entries)
                  ChoiceChip(
                    label: Text(e.value),
                    selected: _depositMethod == e.key,
                    onSelected: (_) => setState(() => _depositMethod = e.key),
                  ),
              ],
            ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(top: 12),
                child: Text(
                  _error!,
                  style: const TextStyle(color: AppColors.danger),
                ),
              ),
            const SizedBox(height: 16),
            SizedBox(
              height: 52,
              child: FilledButton(
                onPressed: _busy ? null : _save,
                child: Text(
                  _walkIn && isToday ? 'Book and check in' : 'Book',
                  style: const TextStyle(
                    fontSize: 16,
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

/// A guest's bill and what can be done with it: check in, take a payment,
/// add a charge, check out, cancel.
class FolioSheet extends ConsumerStatefulWidget {
  const FolioSheet({super.key, required this.bookingId});

  final int bookingId;

  @override
  ConsumerState<FolioSheet> createState() => _FolioSheetState();
}

class _FolioSheetState extends ConsumerState<FolioSheet> {
  Folio? _folio;
  String? _error;
  bool _busy = false;

  HotelRepository get _repo => ref.read(hotelRepositoryProvider);

  @override
  void initState() {
    super.initState();
    _run(() => _repo.folio(widget.bookingId));
  }

  Future<void> _run(Future<Folio> Function() call, [String? done]) async {
    setState(() => _busy = true);
    try {
      final f = await call();
      if (!mounted) return;
      setState(() {
        _folio = f;
        _error = null;
      });
      if (done != null) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(done)));
      }
    } catch (e) {
      if (mounted) setState(() => _error = _message(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  /// Amount and method; with [checkOut] the amount defaults to what is owed.
  Future<(double, String)?> _askPayment(String title, {double? owed}) async {
    final amount = TextEditingController(
      text: owed != null && owed > 0 ? owed.toStringAsFixed(0) : '',
    );
    var method = 'cash';
    final result = await showDialog<(double, String)>(
      context: context,
      builder: (context) => StatefulBuilder(
        builder: (context, setState) => AlertDialog(
          title: Text(title),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: amount,
                autofocus: true,
                keyboardType: TextInputType.number,
                inputFormatters: [FilteringTextInputFormatter.digitsOnly],
                decoration: const InputDecoration(
                  labelText: 'Amount',
                  prefixText: 'UGX ',
                ),
              ),
              const SizedBox(height: 8),
              Wrap(
                spacing: 8,
                children: [
                  for (final e in _methods.entries)
                    ChoiceChip(
                      label: Text(e.value),
                      selected: method == e.key,
                      onSelected: (_) => setState(() => method = e.key),
                    ),
                ],
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('Cancel'),
            ),
            FilledButton(
              onPressed: () {
                final v = double.tryParse(amount.text);
                if (v != null && v > 0) Navigator.pop(context, (v, method));
              },
              child: const Text('Save'),
            ),
          ],
        ),
      ),
    );
    amount.dispose();
    return result;
  }

  Future<void> _addCharge(Folio f) async {
    final what = TextEditingController();
    final amount = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: const Text('Add a charge'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: what,
              autofocus: true,
              textCapitalization: TextCapitalization.sentences,
              decoration: const InputDecoration(
                labelText: 'What for',
                hintText: 'Laundry, minibar...',
              ),
            ),
            TextField(
              controller: amount,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: const InputDecoration(
                labelText: 'Amount',
                prefixText: 'UGX ',
              ),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Add'),
          ),
        ],
      ),
    );
    final value = double.tryParse(amount.text);
    final text = what.text.trim();
    what.dispose();
    amount.dispose();
    if (ok == true && text.isNotEmpty && value != null && value > 0) {
      await _run(
        () => _repo.charge(f.id, description: text, amount: value),
        'Charge added.',
      );
    }
  }

  Future<void> _checkOut(Folio f) async {
    double? amount;
    String? method;
    if (f.balance > 0) {
      final p = await _askPayment('Check out ${f.guestName}', owed: f.balance);
      if (p == null) return;
      (amount, method) = p;
    }
    await _run(
      () => _repo.checkOut(f.id, amount: amount, method: method),
      '${f.guestName} checked out.',
    );
  }

  Future<void> _cancel(Folio f) async {
    final reason = await askReason(
      context,
      'Cancel ${f.guestName}\'s booking?',
      confirmLabel: 'Cancel booking',
      destructive: true,
    );
    if (reason != null) {
      await _run(
        () => _repo.cancel(f.id, reason: reason),
        'Booking cancelled.',
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final f = _folio;
    if (f == null) {
      return SizedBox(
        height: 240,
        child: Center(
          child: _error != null
              ? Text(_error!)
              : const CircularProgressIndicator(),
        ),
      );
    }
    Widget row(String a, double v, {bool bold = false, Color? color}) =>
        Padding(
          padding: const EdgeInsets.symmetric(vertical: 3),
          child: Row(
            children: [
              Expanded(
                child: Text(
                  a,
                  style: TextStyle(fontWeight: bold ? FontWeight.w800 : null),
                ),
              ),
              Text(
                CurrencyFormatter.format(v),
                style: TextStyle(
                  fontWeight: bold ? FontWeight.w800 : FontWeight.w600,
                  color: color,
                ),
              ),
            ],
          ),
        );
    final statusLabel = switch (f.status) {
      'reserved' => 'Reserved',
      'checked_in' => 'Checked in',
      'checked_out' => 'Checked out',
      _ => 'Cancelled',
    };
    return SizedBox(
      height: MediaQuery.sizeOf(context).height * 0.85,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
        children: [
          Text(f.guestName, style: theme.textTheme.headlineSmall),
          Text(
            [
              'Room ${f.room}',
              statusLabel,
              '${DateFormatter.date(f.checkIn)} to ${DateFormatter.date(f.checkOut)}',
              ?f.guestPhone,
            ].join(' · '),
          ),
          const Divider(height: 28),
          row(
            '${f.nights} ${f.nights == 1 ? 'night' : 'nights'} × ${CurrencyFormatter.format(f.rate)}',
            f.roomCharge,
          ),
          for (final (what, amount) in f.charges) row(what, amount),
          const Divider(),
          row('Total', f.total, bold: true),
          for (final (method, amount, note, at) in f.payments)
            row(
              'Paid ${_methods[method] ?? method}${note == null ? '' : ' ($note)'} · ${DateFormatter.date(at)}',
              -amount,
              color: AppColors.success,
            ),
          const Divider(),
          row(
            f.balance > 0 ? 'Still owed' : 'Balance',
            f.balance,
            bold: true,
            color: f.balance > 0 ? AppColors.danger : AppColors.success,
          ),
          if (_error != null)
            Padding(
              padding: const EdgeInsets.only(top: 12),
              child: Text(
                _error!,
                style: const TextStyle(color: AppColors.danger),
              ),
            ),
          const SizedBox(height: 16),
          if (f.status == 'reserved') ...[
            FilledButton.icon(
              onPressed: _busy
                  ? null
                  : () => _run(
                      () => _repo.checkIn(f.id),
                      '${f.guestName} checked in.',
                    ),
              icon: const Icon(Icons.login),
              label: const Text('Check in'),
            ),
            TextButton(
              onPressed: _busy ? null : () => _cancel(f),
              child: const Text('Cancel booking'),
            ),
          ],
          if (f.status == 'reserved' || f.status == 'checked_in')
            OutlinedButton.icon(
              onPressed: _busy
                  ? null
                  : () async {
                      final p = await _askPayment('Take a payment');
                      if (p != null) {
                        await _run(
                          () => _repo.pay(f.id, amount: p.$1, method: p.$2),
                          'Payment recorded.',
                        );
                      }
                    },
              icon: const Icon(Icons.payments_outlined),
              label: const Text('Take a payment'),
            ),
          if (f.status == 'checked_in') ...[
            const SizedBox(height: 8),
            OutlinedButton.icon(
              onPressed: _busy ? null : () => _addCharge(f),
              icon: const Icon(Icons.add_card),
              label: const Text('Add a charge'),
            ),
            const SizedBox(height: 8),
            FilledButton.icon(
              onPressed: _busy ? null : () => _checkOut(f),
              icon: const Icon(Icons.logout),
              label: Text(
                f.balance > 0
                    ? 'Check out (collect ${CurrencyFormatter.format(f.balance)})'
                    : 'Check out',
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// The owner or manager adds rooms and changes rates (with a reason).
class _RoomsSheet extends ConsumerStatefulWidget {
  const _RoomsSheet({required this.rooms, this.storeId});

  final List<RoomState> rooms;
  final int? storeId;

  @override
  ConsumerState<_RoomsSheet> createState() => _RoomsSheetState();
}

class _RoomsSheetState extends ConsumerState<_RoomsSheet> {
  final _number = TextEditingController();
  final _type = TextEditingController(text: 'Standard');
  final _rate = TextEditingController();
  late List<RoomState> _rooms = widget.rooms;
  String? _error;

  Future<void> _reload() async {
    final rooms = await ref
        .read(hotelRepositoryProvider)
        .board(storeId: widget.storeId);
    if (mounted) setState(() => _rooms = rooms);
  }

  Future<void> _add() async {
    final rate = double.tryParse(_rate.text);
    if (_number.text.trim().isEmpty || rate == null || rate <= 0) {
      setState(() => _error = 'Enter the room number and its rate.');
      return;
    }
    try {
      await ref
          .read(hotelRepositoryProvider)
          .addRoom(
            number: _number.text.trim(),
            type: _type.text.trim().isEmpty ? 'Standard' : _type.text.trim(),
            rate: rate,
            storeId: widget.storeId,
          );
      _number.clear();
      _rate.clear();
      setState(() => _error = null);
      await _reload();
    } catch (e) {
      setState(() => _error = _message(e));
    }
  }

  Future<void> _changeRate(RoomState room) async {
    final rate = TextEditingController(text: room.rate.toStringAsFixed(0));
    final reason = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text('Room ${room.number} rate'),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            TextField(
              controller: rate,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: const InputDecoration(
                labelText: 'Rate a night',
                prefixText: 'UGX ',
              ),
            ),
            TextField(
              controller: reason,
              decoration: const InputDecoration(labelText: 'Why?'),
            ),
          ],
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('Cancel'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('Save'),
          ),
        ],
      ),
    );
    final value = double.tryParse(rate.text);
    final why = reason.text.trim();
    rate.dispose();
    reason.dispose();
    if (ok != true || value == null) return;
    try {
      await ref
          .read(hotelRepositoryProvider)
          .updateRoom(
            room.id,
            rate: value,
            reason: why.isEmpty ? 'Rate change' : why,
          );
      await _reload();
    } catch (e) {
      setState(() => _error = _message(e));
    }
  }

  @override
  void dispose() {
    _number.dispose();
    _type.dispose();
    _rate.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.viewInsetsOf(context).bottom),
      child: SizedBox(
        height: MediaQuery.sizeOf(context).height * 0.8,
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 0, 20, 24),
          children: [
            Text(
              'Rooms & rates',
              style: Theme.of(context).textTheme.headlineSmall,
            ),
            for (final r in _rooms)
              ListTile(
                contentPadding: EdgeInsets.zero,
                leading: CircleAvatar(child: Text(r.number)),
                title: Text('Room ${r.number} · ${r.type}'),
                subtitle: Text('${CurrencyFormatter.format(r.rate)} a night'),
                trailing: const Icon(Icons.edit_outlined),
                onTap: () => _changeRate(r),
              ),
            const Divider(height: 28),
            Text('Add a room', style: Theme.of(context).textTheme.titleMedium),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _number,
                    decoration: const InputDecoration(labelText: 'Number'),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _type,
                    textCapitalization: TextCapitalization.words,
                    decoration: const InputDecoration(labelText: 'Type'),
                  ),
                ),
              ],
            ),
            TextField(
              controller: _rate,
              keyboardType: TextInputType.number,
              inputFormatters: [FilteringTextInputFormatter.digitsOnly],
              decoration: const InputDecoration(
                labelText: 'Rate a night',
                prefixText: 'UGX ',
              ),
            ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Text(
                  _error!,
                  style: const TextStyle(color: AppColors.danger),
                ),
              ),
            const SizedBox(height: 12),
            FilledButton.icon(
              onPressed: _add,
              icon: const Icon(Icons.add),
              label: const Text('Add room'),
            ),
          ],
        ),
      ),
    );
  }
}
