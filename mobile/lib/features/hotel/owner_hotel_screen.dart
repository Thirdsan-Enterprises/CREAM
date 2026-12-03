import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../core/api/repositories/stores_repository.dart';
import '../../core/auth/store.dart';
import 'front_desk_screen.dart';

/// The owner's view of the hotel: the front desk of any branch with rooms.
class OwnerHotelScreen extends ConsumerStatefulWidget {
  const OwnerHotelScreen({super.key});

  @override
  ConsumerState<OwnerHotelScreen> createState() => _OwnerHotelScreenState();
}

class _OwnerHotelScreenState extends ConsumerState<OwnerHotelScreen> {
  late final Future<List<Store>> _stores = ref
      .read(storesRepositoryProvider)
      .all()
      .then((all) => all.where((s) => s.hasRooms && s.isActive).toList());
  int? _storeId;

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<List<Store>>(
      future: _stores,
      builder: (context, snapshot) {
        final stores = snapshot.data;
        if (stores == null) {
          return const Center(child: CircularProgressIndicator());
        }
        if (stores.isEmpty) {
          return const Center(
            child: Padding(
              padding: EdgeInsets.all(32),
              child: Text(
                'No branch has hotel rooms. Turn them on for a branch in '
                'Settings > Branches.',
                textAlign: TextAlign.center,
              ),
            ),
          );
        }
        final storeId = _storeId ?? stores.first.id;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (stores.length > 1)
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 12, 16, 0),
                child: Wrap(
                  spacing: 8,
                  children: [
                    for (final s in stores)
                      ChoiceChip(
                        label: Text(s.name),
                        selected: s.id == storeId,
                        onSelected: (_) => setState(() => _storeId = s.id),
                      ),
                  ],
                ),
              ),
            Expanded(
              child: FrontDeskScreen(
                key: ValueKey(storeId),
                storeId: storeId,
                canManage: true,
              ),
            ),
          ],
        );
      },
    );
  }
}
