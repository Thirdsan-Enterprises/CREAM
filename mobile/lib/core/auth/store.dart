class Store {
  Store({
    required this.id,
    required this.name,
    required this.code,
    required this.isMain,
    required this.isActive,
    this.sells = true,
    this.hasRooms = false,
    this.hasBar = false,
  });

  factory Store.fromJson(Map<String, dynamic> json) => Store(
    id: json['id'] as int,
    name: json['name'] as String,
    code: json['code'] as String,
    isMain: json['is_main'] as bool? ?? false,
    isActive: json['is_active'] as bool? ?? true,
    sells: json['sells'] as bool? ?? true,
    hasRooms: json['has_rooms'] as bool? ?? false,
    hasBar: json['has_bar'] as bool? ?? false,
  );

  final int id;
  final String name;
  final String code;
  final bool isMain;
  final bool isActive;

  /// False for a procurement unit of its own that only buys and sends.
  final bool sells;

  /// Hotel rooms (bookings, check-in, room charges) at this branch.
  final bool hasRooms;

  /// A bar: spirits by the shot and open tabs.
  final bool hasBar;
}
