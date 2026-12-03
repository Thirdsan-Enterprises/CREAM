import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api/repositories/stores_repository.dart';
import '../../core/auth/auth_session.dart';
import '../../core/auth/store.dart';
import '../../core/theme/app_theme.dart';
import '../branches/branches_screen.dart';
import '../changes/changes_screen.dart';
import '../catering/catering_screen.dart';
import '../customers/back_office_customers_screen.dart';
import '../reports/reports_screen.dart';
import '../sales/owner_sell_screen.dart';
import '../sales/back_office_sales_screen.dart';
import '../hotel/owner_hotel_screen.dart';
import '../settings/settings_screen.dart';
import '../stock/stocking_screen.dart';
import 'dashboard_screen.dart';
import '../../core/brand.dart';

const _sections = [
  ('Branches', Icons.storefront_outlined, BranchesScreen()),
  ('Dashboard', Icons.dashboard_outlined, DashboardScreen()),
  ('Sell', Icons.point_of_sale, OwnerSellScreen()),
  // A hotel brand gets the front desk (branches with rooms).
  if (isMoonRays) ('Hotel', Icons.hotel_outlined, OwnerHotelScreen()),
  ('Stocking', Icons.local_shipping_outlined, StockingScreen()),
  ('Sales', Icons.receipt_long_outlined, BackOfficeSalesScreen()),
  ('Catering', Icons.celebration_outlined, CateringScreen()),
  ('Customers', Icons.people_outline, BackOfficeCustomersScreen()),
  ('Reports', Icons.bar_chart_outlined, ReportsScreen()),
  ('Changes', Icons.history, ChangesScreen()),
  ('Settings', Icons.settings_outlined, SettingsScreen()),
];

class BackOfficeHomeScreen extends ConsumerStatefulWidget {
  const BackOfficeHomeScreen({super.key});

  @override
  ConsumerState<BackOfficeHomeScreen> createState() =>
      _BackOfficeHomeScreenState();
}

class _BackOfficeHomeScreenState extends ConsumerState<BackOfficeHomeScreen> {
  int _sectionIndex = 0;

  /// Bumped on every pick from the menu, even of the section already open.
  int _visits = 0;

  @override
  Widget build(BuildContext context) {
    final user = ref.watch(authSessionProvider).user;

    void open(int index, {required bool fromDrawer}) {
      setState(() {
        _sectionIndex = index;
        _visits++;
      });
      if (fromDrawer) Navigator.of(context).pop();
    }

    Widget menu({required bool permanent}) => NavigationDrawer(
      selectedIndex: _sectionIndex,
      onDestinationSelected: (index) => open(index, fromDrawer: !permanent),
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(24, 24, 16, 20),
          child: Row(
            children: [
              ClipRRect(
                borderRadius: BorderRadius.circular(10),
                child: Image.asset(
                  Brand.current.iconAsset,
                  width: 44,
                  height: 44,
                  fit: BoxFit.cover,
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      Brand.current.shortName,
                      style: const TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 18,
                        letterSpacing: 1.5,
                      ),
                    ),
                    Text(
                      user?.name ?? '',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
        for (final section in _sections)
          NavigationDrawerDestination(
            icon: Icon(section.$2),
            label: Text(section.$1),
          ),
      ],
    );

    // Only the open section is built, so every visit starts with fresh
    // figures. An IndexedStack kept all of them alive from app start, so
    // the Dashboard still said "Re-Order" after stock had been bought.
    final body = KeyedSubtree(
      key: ValueKey('section-$_sectionIndex-$_visits'),
      child: _sections[_sectionIndex].$3,
    );

    return Theme(
      data: AppTheme.backOffice(),
      // On a computer (the owner's browser) the menu stays open beside the
      // page; on a phone it is a drawer.
      child: LayoutBuilder(
        builder: (context, constraints) {
          final wide = constraints.maxWidth >= 1000;
          return Scaffold(
            appBar: AppBar(
              automaticallyImplyLeading: !wide,
              title: Text(_sections[_sectionIndex].$1),
              actions: [
                const _StoreSwitcher(),
                IconButton(
                  tooltip: 'Sign out',
                  icon: const Icon(Icons.logout),
                  onPressed: () =>
                      ref.read(authSessionProvider.notifier).logout(),
                ),
              ],
            ),
            drawer: wide ? null : menu(permanent: false),
            body: wide
                ? Row(
                    children: [
                      SizedBox(width: 280, child: menu(permanent: true)),
                      Expanded(child: body),
                    ],
                  )
                : body,
          );
        },
      ),
    );
  }
}

class _StoreSwitcher extends ConsumerWidget {
  const _StoreSwitcher();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final selectedStoreId = ref.watch(selectedStoreIdProvider);

    return FutureBuilder<List<Store>>(
      future: ref.read(storesRepositoryProvider).all(),
      builder: (context, snapshot) {
        final stores = snapshot.data ?? [];

        return PopupMenuButton<int?>(
          icon: const Icon(Icons.storefront_outlined),
          tooltip: 'Switch branch',
          initialValue: selectedStoreId,
          onSelected: (value) =>
              ref.read(selectedStoreIdProvider.notifier).state = value,
          itemBuilder: (context) => [
            const PopupMenuItem(value: null, child: Text('All branches')),
            for (final store in stores)
              PopupMenuItem(value: store.id, child: Text(store.name)),
          ],
        );
      },
    );
  }
}
