<?php

namespace App\Providers;

use App\Repositories\Contracts\AffiliateBonusRepositoryInterface;
use App\Repositories\Contracts\AffiliateCommissionRepositoryInterface;
use App\Repositories\Contracts\AffiliatePayoutRepositoryInterface;
use App\Repositories\Contracts\AffiliateRepositoryInterface;
use App\Repositories\Contracts\AffiliateTierRepositoryInterface;
use App\Repositories\Contracts\AttributeRepositoryInterface;
use App\Repositories\Contracts\BannerRepositoryInterface;
use App\Repositories\Contracts\BlogPostRepositoryInterface;
use App\Repositories\Contracts\BranchRepositoryInterface;
use App\Repositories\Contracts\BrandRepositoryInterface;
use App\Repositories\Contracts\BundleRepositoryInterface;
use App\Repositories\Contracts\CartRepositoryInterface;
use App\Repositories\Contracts\CategoryRepositoryInterface;
use App\Repositories\Contracts\CityRepositoryInterface;
use App\Repositories\Contracts\CustomerAddressRepositoryInterface;
use App\Repositories\Contracts\CustomerRepositoryInterface;
use App\Repositories\Contracts\CustomPageRepositoryInterface;
use App\Repositories\Contracts\DiscountCodeRepositoryInterface;
use App\Repositories\Contracts\ExpenseCategoryRepositoryInterface;
use App\Repositories\Contracts\ExpenseRepositoryInterface;
use App\Repositories\Contracts\FlashSaleRepositoryInterface;
use App\Repositories\Contracts\GovernorateRepositoryInterface;
use App\Repositories\Contracts\ImageEmbeddingRepositoryInterface;
use App\Repositories\Contracts\IntegrationClientRepositoryInterface;
use App\Repositories\Contracts\LanguageRepositoryInterface;
use App\Repositories\Contracts\MarketingApiTokenRepositoryInterface;
use App\Repositories\Contracts\MarketingRepositoryInterface;
use App\Repositories\Contracts\MarketingSuggestionRepositoryInterface;
use App\Repositories\Contracts\OrderRepositoryInterface;
use App\Repositories\Contracts\OrderReturnRepositoryInterface;
use App\Repositories\Contracts\PackagingOptionRepositoryInterface;
use App\Repositories\Contracts\PaymentMethodRepositoryInterface;
use App\Repositories\Contracts\ProductListItemRepositoryInterface;
use App\Repositories\Contracts\ProductRepositoryInterface;
use App\Repositories\Contracts\ProductVideoRepositoryInterface;
use App\Repositories\Contracts\PurchaseOrderRepositoryInterface;
use App\Repositories\Contracts\QrCodeRepositoryInterface;
use App\Repositories\Contracts\ReportRepositoryInterface;
use App\Repositories\Contracts\RetentionRepositoryInterface;
use App\Repositories\Contracts\ReviewRepositoryInterface;
use App\Repositories\Contracts\ShippingCompanyRepositoryInterface;
use App\Repositories\Contracts\StaticPageRepositoryInterface;
use App\Repositories\Contracts\StockAdjustmentRepositoryInterface;
use App\Repositories\Contracts\StockLevelRepositoryInterface;
use App\Repositories\Contracts\StockMovementRepositoryInterface;
use App\Repositories\Contracts\StockTransferRepositoryInterface;
use App\Repositories\Contracts\SupplierRepositoryInterface;
use App\Repositories\Contracts\TagRepositoryInterface;
use App\Repositories\Contracts\WishlistItemRepositoryInterface;
use App\Repositories\Eloquent\AffiliateBonusRepository;
use App\Repositories\Eloquent\AffiliateCommissionRepository;
use App\Repositories\Eloquent\AffiliatePayoutRepository;
use App\Repositories\Eloquent\AffiliateRepository;
use App\Repositories\Eloquent\AffiliateTierRepository;
use App\Repositories\Eloquent\AttributeRepository;
use App\Repositories\Eloquent\BannerRepository;
use App\Repositories\Eloquent\BlogPostRepository;
use App\Repositories\Eloquent\BranchRepository;
use App\Repositories\Eloquent\BrandRepository;
use App\Repositories\Eloquent\BundleRepository;
use App\Repositories\Eloquent\CartRepository;
use App\Repositories\Eloquent\CategoryRepository;
use App\Repositories\Eloquent\CityRepository;
use App\Repositories\Eloquent\CustomerAddressRepository;
use App\Repositories\Eloquent\CustomerRepository;
use App\Repositories\Eloquent\CustomPageRepository;
use App\Repositories\Eloquent\DiscountCodeRepository;
use App\Repositories\Eloquent\ExpenseCategoryRepository;
use App\Repositories\Eloquent\ExpenseRepository;
use App\Repositories\Eloquent\FlashSaleRepository;
use App\Repositories\Eloquent\GovernorateRepository;
use App\Repositories\Eloquent\ImageEmbeddingRepository;
use App\Repositories\Eloquent\IntegrationClientRepository;
use App\Repositories\Eloquent\LanguageRepository;
use App\Repositories\Eloquent\MarketingApiTokenRepository;
use App\Repositories\Eloquent\MarketingRepository;
use App\Repositories\Eloquent\MarketingSuggestionRepository;
use App\Repositories\Eloquent\OrderRepository;
use App\Repositories\Eloquent\OrderReturnRepository;
use App\Repositories\Eloquent\PackagingOptionRepository;
use App\Repositories\Eloquent\PaymentMethodRepository;
use App\Repositories\Eloquent\ProductListItemRepository;
use App\Repositories\Eloquent\ProductRepository;
use App\Repositories\Eloquent\ProductVideoRepository;
use App\Repositories\Eloquent\PurchaseOrderRepository;
use App\Repositories\Eloquent\QrCodeRepository;
use App\Repositories\Eloquent\ReportRepository;
use App\Repositories\Eloquent\RetentionRepository;
use App\Repositories\Eloquent\ReviewRepository;
use App\Repositories\Eloquent\ShippingCompanyRepository;
use App\Repositories\Eloquent\StaticPageRepository;
use App\Repositories\Eloquent\StockAdjustmentRepository;
use App\Repositories\Eloquent\StockLevelRepository;
use App\Repositories\Eloquent\StockMovementRepository;
use App\Repositories\Eloquent\StockTransferRepository;
use App\Repositories\Eloquent\SupplierRepository;
use App\Repositories\Eloquent\TagRepository;
use App\Repositories\Eloquent\WishlistItemRepository;
use Illuminate\Support\ServiceProvider;

class RepositoryServiceProvider extends ServiceProvider
{
    /** interface => implementation. Add new repositories here. */
    public array $bindings = [
        AffiliateRepositoryInterface::class => AffiliateRepository::class,
        AffiliateTierRepositoryInterface::class => AffiliateTierRepository::class,
        AffiliatePayoutRepositoryInterface::class => AffiliatePayoutRepository::class,
        AffiliateCommissionRepositoryInterface::class => AffiliateCommissionRepository::class,
        AffiliateBonusRepositoryInterface::class => AffiliateBonusRepository::class,
        ReviewRepositoryInterface::class => ReviewRepository::class,
        CustomPageRepositoryInterface::class => CustomPageRepository::class,
        StaticPageRepositoryInterface::class => StaticPageRepository::class,
        BlogPostRepositoryInterface::class => BlogPostRepository::class,
        ProductListItemRepositoryInterface::class => ProductListItemRepository::class,
        WishlistItemRepositoryInterface::class => WishlistItemRepository::class,
        LanguageRepositoryInterface::class => LanguageRepository::class,
        BrandRepositoryInterface::class => BrandRepository::class,
        TagRepositoryInterface::class => TagRepository::class,
        AttributeRepositoryInterface::class => AttributeRepository::class,
        CategoryRepositoryInterface::class => CategoryRepository::class,
        ProductRepositoryInterface::class => ProductRepository::class,
        ProductVideoRepositoryInterface::class => ProductVideoRepository::class,
        CityRepositoryInterface::class => CityRepository::class,
        GovernorateRepositoryInterface::class => GovernorateRepository::class,
        BranchRepositoryInterface::class => BranchRepository::class,
        ReportRepositoryInterface::class => ReportRepository::class,
        SupplierRepositoryInterface::class => SupplierRepository::class,
        ShippingCompanyRepositoryInterface::class => ShippingCompanyRepository::class,
        PaymentMethodRepositoryInterface::class => PaymentMethodRepository::class,
        BannerRepositoryInterface::class => BannerRepository::class,
        ExpenseCategoryRepositoryInterface::class => ExpenseCategoryRepository::class,
        ExpenseRepositoryInterface::class => ExpenseRepository::class,
        PurchaseOrderRepositoryInterface::class => PurchaseOrderRepository::class,
        StockTransferRepositoryInterface::class => StockTransferRepository::class,
        StockAdjustmentRepositoryInterface::class => StockAdjustmentRepository::class,
        StockLevelRepositoryInterface::class => StockLevelRepository::class,
        StockMovementRepositoryInterface::class => StockMovementRepository::class,
        DiscountCodeRepositoryInterface::class => DiscountCodeRepository::class,
        FlashSaleRepositoryInterface::class => FlashSaleRepository::class,
        BundleRepositoryInterface::class => BundleRepository::class,
        PackagingOptionRepositoryInterface::class => PackagingOptionRepository::class,
        OrderRepositoryInterface::class => OrderRepository::class,
        OrderReturnRepositoryInterface::class => OrderReturnRepository::class,
        CustomerRepositoryInterface::class => CustomerRepository::class,
        CustomerAddressRepositoryInterface::class => CustomerAddressRepository::class,
        CartRepositoryInterface::class => CartRepository::class,
        IntegrationClientRepositoryInterface::class => IntegrationClientRepository::class,
        QrCodeRepositoryInterface::class => QrCodeRepository::class,
        RetentionRepositoryInterface::class => RetentionRepository::class,
        ImageEmbeddingRepositoryInterface::class => ImageEmbeddingRepository::class,
        MarketingApiTokenRepositoryInterface::class => MarketingApiTokenRepository::class,
        MarketingRepositoryInterface::class => MarketingRepository::class,
        MarketingSuggestionRepositoryInterface::class => MarketingSuggestionRepository::class,
    ];
}
