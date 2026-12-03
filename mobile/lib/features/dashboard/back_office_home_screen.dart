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

    return Theme(
      data: AppTheme.backOffice(),
      child: Scaffold(
        appBar: AppBar(
          title: Text(_sections[_sectionIndex].$1),
          actions: [
            const _StoreSwitcher(),
            IconButton(
              icon: const Icon(Icons.logout),
              onPressed: () => ref.read(authSessionProvider.notifier).logout(),
            ),
          ],
        ),
        drawer: NavigationDrawer(
          selectedIndex: _sectionIndex,
          onDestinationSelected: (index) {
            setState(() {
              _sectionIndex = index;
              _visits++;
            });
            Navigator.of(context).pop();
          },
          children: [
            DrawerHeader(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisAlignment: MainAxisAlignment.end,
                children: [
                  Text(
                    Brand.current.shortName,
                    style: const TextStyle(
                      fontWeight: FontWeight.w700,
                      fontSize: 24,
                    ),
                  ),
                  Text(user?.name ?? ''),
                ],
              ),
            ),
            for (final section in _sections)
              NavigationDrawerDestination(
                icon: Icon(section.$2),
                label: Text(section.$1),
              ),
          ],
        ),
        // Only the open section is built, so every visit starts with fresh
        // figures. An IndexedStack kept all of them alive from app start, so
        // the Dashboard still said "Re-Order" after stock had been bought.
        body: KeyedSubtree(
          key: ValueKey('section-$_sectionIndex-$_visits'),
          child: _sections[_sectionIndex].$3,
        ),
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
