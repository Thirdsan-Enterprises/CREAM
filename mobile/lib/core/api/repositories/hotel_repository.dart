import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart';

import '../../auth/auth_session.dart';
import '../api_client.dart';

double _n(Object? v) => (v as num?)?.toDouble() ?? 0;
final _day = DateFormat('yyyy-MM-dd');

class Booking {
  Booking.fromJson(Map<String, dynamic> json)
    : id = json['id'] as int,
      roomId = json['room_id'] as int,
      room = json['room']?.toString() ?? '',
      guestName = json['guest_name'] as String,
      guestPhone = json['guest_phone'] as String?,
      guests = json['guests'] as int? ?? 1,
      checkIn = DateTime.parse(json['check_in_date'] as String),
      checkOut = DateTime.parse(json['check_out_date'] as String),
      nights = json['nights'] as int? ?? 1,
      rate = _n(json['rate']),
      status = json['status'] as String,
      balance = _n(json['balance']);

  final int id;
  final int roomId;
  final String room;
  final String guestName;
  final String? guestPhone;
  final int guests;
  final DateTime checkIn;
  final DateTime checkOut;
  final int nights;
  final double rate;

  /// reserved, checked_in, checked_out, cancelled
  final String status;
  final double balance;
}

/// A guest's bill: nights, charges and payments.
class Folio extends Booking {
  Folio.fromJson(super.json)
    : roomCharge = _n(json['room_charge']),
      total = _n(json['total']),
      paid = _n(json['paid']),
      charges = [
        for (final c in json['charges'] as List<dynamic>? ?? const [])
          ((c as Map)['description'] as String, _n(c['amount'])),
      ],
      payments = [
        for (final p in json['payments'] as List<dynamic>? ?? const [])
          (
            (p as Map)['method'] as String,
            _n(p['amount']),
            p['note'] as String?,
            DateTime.parse(p['at'] as String),
          ),
      ],
      super.fromJson();

  final double roomCharge;
  final double total;
  final double paid;

  /// (description, amount)
  final List<(String, double)> charges;

  /// (method, amount, note, when)
  final List<(String, double, String?, DateTime)> payments;
}

class RoomState {
  RoomState.fromJson(Map<String, dynamic> json)
    : id = json['id'] as int,
      number = json['number'].toString(),
      type = json['type'] as String? ?? 'Standard',
      rate = _n(json['rate']),
      status = json['status'] as String,
      booking = json['booking'] == null
          ? null
          : Booking.fromJson(json['booking'] as Map<String, dynamic>),
      next = json['next_booking'] == null
          ? null
          : Booking.fromJson(json['next_booking'] as Map<String, dynamic>);

  final int id;
  final String number;
  final String type;
  final double rate;

  /// free, arriving, occupied
  final String status;
  final Booking? booking;
  final Booking? next;
}

class HotelSummary {
  HotelSummary.fromJson(Map<String, dynamic> json)
    : collected = _n(json['collected']),
      rooms = json['rooms'] as int? ?? 0,
      occupied = json['occupied'] as int? ?? 0,
      occupancyPct = (json['occupancy_pct'] as num?)?.toInt() ?? 0,
      arrivals = json['arrivals'] as int? ?? 0,
      departures = json['departures'] as int? ?? 0;

  final double collected;
  final int rooms;
  final int occupied;
  final int occupancyPct;
  final int arrivals;
  final int departures;
}

class HotelRepository {
  HotelRepository(this._api);

  final ApiClient _api;

  Future<List<RoomState>> board({int? storeId}) async {
    final body = await _api.get('/hotel/board', query: {'store_id': ?storeId});
    return (body['rooms'] as List<dynamic>)
        .map((e) => RoomState.fromJson(e as Map<String, dynamic>))
        .toList();
  }

  Future<HotelSummary> summary({int? storeId}) async => HotelSummary.fromJson(
    await _api.get('/hotel/summary', query: {'store_id': ?storeId}),
  );

  Future<void> addRoom({
    required String number,
    required String type,
    required double rate,
    int? storeId,
  }) => _api.post(
    '/rooms',
    data: {'number': number, 'type': type, 'rate': rate, 'store_id': ?storeId},
  );

  Future<void> updateRoom(
    int roomId, {
    double? rate,
    String? type,
    bool? isActive,
    String? reason,
  }) => _api.patch(
    '/rooms/$roomId',
    data: {
      'rate': ?rate,
      'type': ?type,
      'is_active': ?isActive,
      'reason': ?reason,
    },
  );

  Future<Folio> book({
    required int roomId,
    required String guestName,
    String? guestPhone,
    String? guestIdNumber,
    int guests = 1,
    required DateTime checkIn,
    required DateTime checkOut,
    double? rate,
    double? deposit,
    String? depositMethod,
    bool checkInNow = false,
  }) async => Folio.fromJson(
    await _api.post(
      '/bookings',
      data: {
        'room_id': roomId,
        'guest_name': guestName,
        'guest_phone': ?guestPhone,
        'guest_id_number': ?guestIdNumber,
        'guests': guests,
        'check_in_date': _day.format(checkIn),
        'check_out_date': _day.format(checkOut),
        'rate': ?rate,
        'deposit': ?deposit,
        'deposit_method': ?depositMethod,
        'check_in_now': checkInNow,
      },
    ),
  );

  Future<Folio> folio(int bookingId) async =>
      Folio.fromJson(await _api.get('/bookings/$bookingId'));

  Future<Folio> checkIn(int bookingId) async =>
      Folio.fromJson(await _api.post('/bookings/$bookingId/check-in'));

  Future<Folio> pay(
    int bookingId, {
    required double amount,
    required String method,
  }) async => Folio.fromJson(
    await _api.post(
      '/bookings/$bookingId/payments',
      data: {'amount': amount, 'method': method},
    ),
  );

  Future<Folio> charge(
    int bookingId, {
    required String description,
    required double amount,
  }) async => Folio.fromJson(
    await _api.post(
      '/bookings/$bookingId/charges',
      data: {'description': description, 'amount': amount},
    ),
  );

  Future<Folio> checkOut(
    int bookingId, {
    double? amount,
    String? method,
  }) async => Folio.fromJson(
    await _api.post(
      '/bookings/$bookingId/check-out',
      data: {'amount': ?amount, 'method': ?method},
    ),
  );

  Future<Folio> cancel(int bookingId, {required String reason}) async =>
      Folio.fromJson(
        await _api.post(
          '/bookings/$bookingId/cancel',
          data: {'reason': reason},
        ),
      );
}

final hotelRepositoryProvider = Provider<HotelRepository>(
  (ref) => HotelRepository(ref.watch(apiClientProvider)),
);
