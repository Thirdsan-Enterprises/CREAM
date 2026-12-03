/// Which client this build of the app is for. One codebase serves several
/// restaurants; each build picks its brand with
///   flutter build ... --dart-define=BRAND=moonrays
/// and Android builds pick the matching flavour (app id, name, icon):
///   flutter build apk --flavor moonrays --dart-define=BRAND=moonrays
/// Without BRAND the app is Cream, as it always was.
const String brandId = String.fromEnvironment('BRAND', defaultValue: 'cream');

/// True for the Moon Rays build. Compile-time, so colours stay `const`.
const bool isMoonRays = brandId == 'moonrays';

/// Names, words and pictures that differ between clients.
class Brand {
  const Brand._({
    required this.id,
    required this.appName,
    required this.shortName,
    required this.fullName,
    required this.receiptTitle,
    required this.tagline,
    required this.monogram,
    required this.iconAsset,
  });

  final String id;

  /// "Cream POS": window title, app name.
  final String appName;

  /// "CREAM": the big word on the sign-in screen and menus.
  final String shortName;

  /// "Cream Restaurant & Catering Services": documents' author.
  final String fullName;

  /// The header of printed documents.
  final String receiptTitle;
  final String tagline;

  /// The small letters under the mark on the sign-in screen; may be empty.
  final String monogram;

  /// The square app icon, used on the sign-in screen and in PDFs.
  final String iconAsset;

  /// For file names: "cream-receipt-12.pdf".
  String get filePrefix => id;

  static const cream = Brand._(
    id: 'cream',
    appName: 'Cream POS',
    shortName: 'CREAM',
    fullName: 'Cream Restaurant & Catering Services',
    receiptTitle: 'CREAM RESTAURANT & CATERING',
    tagline: 'we serve beyond your desire',
    monogram: 'CSC',
    iconAsset: 'assets/branding/app_icon_master.png',
  );

  static const moonRays = Brand._(
    id: 'moonrays',
    appName: 'Moon Rays POS',
    shortName: 'MOON RAYS',
    fullName: 'Moon Rays Hotel & Restaurants',
    receiptTitle: 'MOON RAYS HOTEL & RESTAURANTS',
    tagline: 'good food, warm stays',
    monogram: '',
    iconAsset: 'assets/branding/moonrays/icon.png',
  );

  static const current = isMoonRays ? moonRays : cream;
}
