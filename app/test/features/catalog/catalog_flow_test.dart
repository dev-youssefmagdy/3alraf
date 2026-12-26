import 'dart:io';

import 'package:app/app.dart';
import 'package:app/features/store/application/store_controller.dart';
import 'package:app/features/auth/application/auth_controller.dart';
import 'package:app/features/auth/presentation/login_page.dart';
import 'package:app/features/catalog/application/catalog_providers.dart';
import 'package:app/features/catalog/data/catalog_models.dart';
import 'package:app/features/wishlist/application/wishlist_controller.dart';
import 'package:app/features/orders/application/proof_picker.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';

import '../../support/catalog_fixtures.dart';
import '../../support/harness.dart';

void bigScreen(WidgetTester tester) {
  tester.view.physicalSize = const Size(1000, 2400);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.reset);
}

String? header(RequestOptions o, String name) => o.headers[name] as String?;

ResponseBody? Function(RequestOptions) api({
  Map<String, Object?>? product,
  bool listingTwoPages = false,
}) => (o) {
  switch (o.path) {
    case '/home':
      return envelope(homeJson());
    case '/bundles':
      return envelope(<Object>[]);
    case '/menu':
      return envelope(<Object>[]);
    case '/products/serum':
    case '/products/soap':
      return envelope(product ?? variableProductJson());
    case '/cart/items':
      return envelope({'items': <Object>[]}, status: 200);
    case '/stock-requests':
      return envelope(null, status: 201);
    case '/categories/skincare':
      return envelope({
        'id': 1,
        'name': 'Skincare',
        'slug': 'skincare',
        'image': null,
        'description': null,
        'breadcrumbs': <Object>[],
        'children': <Object>[],
      });
    case '/catalog':
      final page = o.queryParameters['page'] as int? ?? 1;
      return paged(
        [card(page * 10 + 1, 'p${page}a'), card(page * 10 + 2, 'p${page}b')],
        page: page,
        last: listingTwoPages ? 2 : 1,
        total: 4,
      );
  }
  return null;
};

void main() {
  testWidgets('home renders sections and opens a product; add to cart posts '
      'product, variant and quantity', (tester) async {
    bigScreen(tester);
    final env = TestEnv(prefs: {'onboarding_done': true}, extra: api());
    await env.pumpApp(tester);
    expect(find.text('Product serum'), findsOneWidget);
    expect(find.text('مقترح لك'), findsOneWidget);
    expect(find.text('Skincare'), findsOneWidget);

    await tester.tap(find.text('Product serum'));
    await tester.pumpAndSettle();
    expect(find.text('Shirt'), findsWidgets);
    // Default variant (S / Red) price is shown.
    expect(find.textContaining('110'), findsWidgets);

    // The sticky buy bar's button (related cards have their own CTA).
    await tester.tap(
      find.descendant(
        of: find.byKey(const ValueKey('product-buy-bar')),
        matching: find.widgetWithText(FilledButton, 'أضف إلى السلة'),
      ),
    );
    await tester.pumpAndSettle();
    final post = env.requestsTo('/cart/items').single;
    expect(post.method, 'POST');
    expect(post.data, {'product_id': 5, 'variant_id': 100, 'quantity': 1});
  });

  testWidgets('sold-out product offers notify-me and posts the request', (
    tester,
  ) async {
    bigScreen(tester);
    final env = TestEnv(
      prefs: {'onboarding_done': true},
      extra: api(product: simpleProductJson(inStock: false)),
    );
    await env.pumpApp(tester);
    await tester.tap(find.text('Product serum'));
    await tester.pumpAndSettle();
    expect(find.widgetWithText(FilledButton, 'أضف إلى السلة'), findsNothing);
    // Notify-me is a Sun (filled) button in the redesign.
    await tester.tap(find.widgetWithText(FilledButton, 'أعلمني عند التوفر'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).at(0), 'Mona');
    await tester.enterText(find.byType(TextFormField).at(1), '1001234567');
    await tester.tap(find.widgetWithText(FilledButton, 'إرسال الطلب'));
    await tester.pumpAndSettle();
    final post = env.requestsTo('/stock-requests').single;
    expect(post.data, {'product_id': 6, 'name': 'Mona', 'phone': '1001234567'});
  });

  testWidgets('category listing: infinite scroll loads page 2 and the sort '
      'sheet restarts the query', (tester) async {
    bigScreen(tester);
    final env = TestEnv(
      prefs: {'onboarding_done': true},
      extra: api(listingTwoPages: true),
    );
    await env.pumpApp(tester);
    await tester.tap(find.text('Skincare'));
    await tester.pumpAndSettle();
    expect(find.text('Product p1a'), findsOneWidget);
    final calls = env.requestsTo('/catalog');
    expect(calls.first.queryParameters['category'], 'skincare');
    expect(calls.first.queryParameters['page'], 1);

    await tester.drag(find.byType(CustomScrollView), const Offset(0, -2000));
    await tester.pumpAndSettle();
    expect(
      env.requestsTo('/catalog').any((r) => r.queryParameters['page'] == 2),
      isTrue,
    );

    await tester.tap(find.text('الأحدث'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('السعر: من الأقل للأعلى'));
    await tester.pumpAndSettle();
    final sorted = env
        .requestsTo('/catalog')
        .where((r) => r.queryParameters['sort'] == 'price_asc')
        .toList();
    expect(sorted.first.queryParameters['page'], 1);
  });

  testWidgets('guest tapping a heart is sent to sign in', (tester) async {
    bigScreen(tester);
    final env = TestEnv(prefs: {'onboarding_done': true}, extra: api());
    await env.pumpApp(tester);
    await tester.tap(
      find.byIcon(Icons.favorite_border_rounded).first,
      warnIfMissed: false,
    );
    await tester.pumpAndSettle();
    expect(find.byType(LoginPage), findsOneWidget);
  });

  test('catalog repository: params, pagination, stock request body', () async {
    final env = TestEnv(extra: api(listingTwoPages: true));
    final c = await env.container();
    await bootStore(c);
    final repo = c.read(catalogRepositoryProvider);
    final page = await repo.catalog(
      const CatalogQuery(brand: 'sony', brandIds: {2, 1}, priceMax: '50'),
      page: 1,
    );
    expect(page.items.length, 2);
    expect(page.page.hasMore, isTrue);
    final q = env.requestsTo('/catalog').single.uri.query;
    expect(q, contains('brand=sony'));
    expect(q, contains('brands%5B%5D=1&brands%5B%5D=2'));
    expect(q, contains('price_max=50'));
  });

  test('a language change refetches home and rebuilds listings', () async {
    final env = TestEnv(extra: api());
    final c = await env.container();
    await bootStore(c);
    await c.read(homeProvider.future);
    expect(header(env.requestsTo('/home').last, 'Accept-Language'), 'ar');

    const scope = ListingScope(category: 'skincare');
    c.listen(listingProvider(scope), (_, _) {});
    await Future<void>.delayed(const Duration(milliseconds: 50));
    expect(c.read(listingProvider(scope)).items, isNotEmpty);
    final before = env.requestsTo('/catalog').length;

    await c.read(storeControllerProvider.notifier).chooseLocale('en');
    await c.read(homeProvider.future);
    expect(header(env.requestsTo('/home').last, 'Accept-Language'), 'en');
    expect(env.requestsTo('/home').length, 2);
    await Future<void>.delayed(const Duration(milliseconds: 50));
    final catalog = env.requestsTo('/catalog');
    expect(catalog.length, greaterThan(before));
    expect(header(catalog.last, 'Accept-Language'), 'en');
  });

  test('wishlist: loads for a signed-in customer, toggle removes optimistic '
      'and it empties on sign-out', () async {
    final env = TestEnv(
      extra: (o) {
        switch (o.path) {
          case '/auth/me':
            return envelope({'id': 7, 'name': 'Mona', 'email': 'm@x.test'});
          case '/wishlist':
            return envelope([card(1, 'serum'), card(2, 'cream')]);
          case '/wishlist/1/toggle':
            return envelope({'in_wishlist': false});
        }
        return null;
      },
    );
    final c = await env.container();
    await env.secrets.write('auth_token', '12|secret');
    c.listen(wishlistProvider, (_, _) {});
    await bootStore(c);
    await Future<void>.delayed(const Duration(milliseconds: 50));
    expect(c.read(wishlistProvider).ids, {1, 2});

    final result = await c.read(wishlistProvider.notifier).toggle(1);
    expect(result, isFalse);
    expect(c.read(wishlistProvider).ids, {2});

    await c.read(authControllerProvider.notifier).logout();
    await Future<void>.delayed(const Duration(milliseconds: 50));
    expect(c.read(wishlistProvider).items, isEmpty);
  });

  testWidgets('photo search: camera, upload, then the closest products', (
    tester,
  ) async {
    bigScreen(tester);
    final dir = Directory.systemTemp.createTempSync('photo');
    addTearDown(() => dir.deleteSync(recursive: true));
    final photo = File('${dir.path}/p.jpg')..writeAsBytesSync([1, 2, 3]);
    ImageSource? asked;
    final calls = <String>[];
    final base = api();
    final env = TestEnv(
      prefs: {'onboarding_done': true},
      extra: (o) {
        if (o.path == '/catalog/image') {
          expect((o.data as FormData).files.single.key, 'image');
          return envelope({'image': 'tok'});
        }
        if (o.path == '/catalog') {
          calls.add('${o.queryParameters['image']}');
        }
        return base(o);
      },
    );
    await env.init();
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          ...env.overrides,
          proofPickerProvider.overrideWithValue((source) async {
            asked = source;
            return photo.path;
          }),
        ],
        child: const AlrafApp(),
      ),
    );
    await settle(tester);
    tester.element(find.text('Product serum')).push('/search');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('photo-search')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('التقاط صورة'));
    await tester.pump();
    // The multipart file is read from the disk, outside the fake clock.
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 200)),
    );
    await tester.pumpAndSettle();
    expect(asked, ImageSource.camera);
    expect(calls, ['tok']);
    expect(find.text('منتجات شبه صورتك'), findsWidgets);
    expect(find.text('الأقرب للصورة'), findsOneWidget);
  });
}
