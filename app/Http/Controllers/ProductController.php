<?php

namespace App\Http\Controllers;
use App\Models\Product;
use App\Models\ProductOrder;
use App\Models\PaymentCheck;
use App\Models\Gateway;
use App\Models\Owner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use App\Services\GatewayService;
use App\Services\SubscriptionService;
use App\Traits\ResponseTrait;
use Illuminate\Support\Facades\Session;

class ProductController extends Controller
{

    use ResponseTrait;
    public $gatewayService;

    public function __construct()
    {
        $this->gatewayService = new GatewayService;
    }
    // Start filter
    public function index(Request $request, SubscriptionService $subscriptionService)
    {
        // Find the owner record linked to the current user
        $owner = Owner::where('user_id', Auth::id())->firstOrFail();

        // Query products belonging to this owner
        $query = Product::where('owner_user_id', $owner->id);

        // Retrieve any filter values from the request
        $type = $request->input('type');
        $category = $request->input('category');

        // Display the earnings
        $currentPlan     = $subscriptionService->getCurrentPlan();
        $packageMarkup   = $currentPlan?->commission_markup   ?? (defaultFreePackage()?->commission_markup ?? 3.0); // lapsed → Free rate, as CommissionService charges
        $packageDiscount = $currentPlan?->commission_discount ?? 0.0;

        // Apply type filter if selected
        if (!empty($type)) {
            $query->where('type', $type);
        }

        // Apply category filter if selected
        if (!empty($category)) {
            $query->where('category', $category);
        }

        // 12 per page keeps the product card grid evenly balanced (2/3/4-col rows)
        $products = $query
            ->with('productCategory')
            ->paginate(12)
            ->appends([
                'type' => $type,
                'category' => $category,
            ]);

        // Caretaker-dispatch can only be delegated if the owner actually has a maintainer to
        // receive the queue — gate the toggle on it (an empty "caretaker handles dispatch" state
        // otherwise claims a dispatch actor that doesn't exist).
        $hasMaintainer = \App\Models\Maintainer::where('owner_user_id', Auth::id())->exists();
        // The Dispatch queue shows a caretaker only the orders from properties they're assigned to.
        $caretakerOnProperty = $hasMaintainer && \App\Models\Property::where('owner_user_id', Auth::id())->whereNotNull('maintainer_id')->exists();

        // Closed marketplace: why, so the owner isn't left guessing (admin suspension shows its reason).
        $marketplaceBlock = app(\App\Services\OwnerStandingService::class)->marketplaceBlock((int) Auth::id());

        // Pass the products and filter values to the view
        return view('owner.products.index', compact('products', 'type', 'category', 'packageMarkup', 'packageDiscount', 'owner', 'hasMaintainer', 'caretakerOnProperty', 'marketplaceBlock'));
    }

    // For owners to create a new product/service

    public function create(SubscriptionService $subscriptionService)
    {
        if ($blocked = $this->sellingBlockedMessage() ?? $this->listingCapMessage()) {
            return redirect()->route('owner.products.index')->with('error', $blocked);
        }
        $currentPlan     = $subscriptionService->getCurrentPlan();
        $packageMarkup   = $currentPlan?->commission_markup   ?? (defaultFreePackage()?->commission_markup ?? 3.0); // lapsed → Free rate, as CommissionService charges
        $packageDiscount = $currentPlan?->commission_discount ?? 0.0;
    
        return view('owner.products.create', compact('packageMarkup', 'packageDiscount'));
    }

    // Store new product/service
    public function store(Request $request)
    {
        if ($blocked = $this->sellingBlockedMessage() ?? $this->listingCapMessage()) {
            return redirect()->route('owner.products.index')->with('error', $blocked);
        }
        $request->validate([
            'name'                => 'required|string|max:255',
            'description'         => 'nullable|string',
            'price'               => 'required|numeric|min:1',
            'category'            => 'required|string',
            'product_category_id' => 'nullable|exists:product_categories,id',
            'type'                => 'required|string',
            'images'              => 'required|array|min:1',
            'images.*'            => 'nullable|image|mimes:jpeg,png,jpg,gif',
        ]);
    
        $product = new Product($request->except('images'));
    
        $owner = Owner::where('user_id', Auth::id())->firstOrFail();
        $product->owner_user_id      = $owner->id;
        $product->product_category_id = $request->product_category_id;
    
        $imagePaths = [];
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $imagePaths[] = $image->store('products', 'public');
            }
        }
        if (!empty($imagePaths)) {
            $product->images = json_encode($imagePaths);
        }
    
        $product->save();
    
        return redirect()->route('owner.products.index')
            ->with('success', 'Product created successfully.');
    }

    // Edit existing product/service
    public function edit(Product $product, SubscriptionService $subscriptionService)
    {
        $this->authorizeOwner($product);
        if ($blocked = $this->sellingBlockedMessage()) {
            return redirect()->route('owner.products.index')->with('error', $blocked);
        }

        $currentPlan     = $subscriptionService->getCurrentPlan();
        $packageMarkup   = $currentPlan?->commission_markup   ?? (defaultFreePackage()?->commission_markup ?? 3.0); // lapsed → Free rate, as CommissionService charges
        $packageDiscount = $currentPlan?->commission_discount ?? 0.0;
    
        return view('owner.products.edit', compact('product', 'packageMarkup', 'packageDiscount'));
    }

    // Update product/service
    public function update(Request $request, Product $product)
    {
        $this->authorizeOwner($product);
        if ($blocked = $this->sellingBlockedMessage()) {
            return redirect()->route('owner.products.index')->with('error', $blocked);
        }

        $request->validate([
            'name'                => 'required|string|max:255',
            'description'         => 'nullable|string',
            'price'               => 'required|numeric|min:1',
            'category'            => 'required|string',
            'product_category_id' => 'nullable|exists:product_categories,id',
            'type'                => 'required|string',
            'images.*'            => 'image|mimes:jpeg,png,jpg,gif',
            'delete_images'       => 'array',
            'delete_images.*'     => 'string',
        ]);
    
        $product->update($request->except(['images', 'delete_images']));
        $product->product_category_id = $request->product_category_id;
    
        $existingImages = json_decode($product->images, true) ?: [];
    
        if ($request->has('delete_images')) {
            foreach ($request->input('delete_images') as $deleteImage) {
                if (($key = array_search($deleteImage, $existingImages)) !== false) {
                    unset($existingImages[$key]);
                    Storage::disk('public')->delete($deleteImage);
                }
            }
        }
    
        if ($request->hasFile('images')) {
            foreach ($request->file('images') as $image) {
                $existingImages[] = $image->store('products', 'public');
            }
        }
    
        $product->images = json_encode(array_values($existingImages));
        $product->save();
    
        return redirect()->route('owner.products.index')
            ->with('success', 'Product updated successfully.');
    }

     // Delete product/service
    public function destroy(Product $product) {
        $this->authorizeOwner($product);
        $product->delete();
        return redirect()->route('owner.products.index')->with('success', 'Product deleted successfully.');
    }

    /** Guard against IDOR: a product may only be touched by the owner who owns it.
     *  products.owner_user_id stores owners.id (see store()), so resolve that and compare. */
    private function authorizeOwner(Product $product): void
    {
        $ownerId = Owner::where('user_id', Auth::id())->value('id');
        abort_if(! $ownerId || (int) $product->owner_user_id !== (int) $ownerId, 403);
    }

    // For tenants to view products/services
    public function showProductsForTenant(Request $request) {
        $tenant = Auth::user();

        // Tenant has owner_user_id referencing owners.user_id
        $owner = Owner::where('user_id', $tenant->owner_user_id)->firstOrFail();  

        // Get distinct categories for this owner's products
        $categories = Product::where('owner_user_id', $owner->id)
            ->select('category')
            ->distinct()
            ->pluck('category');

        // Closed shop (owner paused, or suspended by an admin) → the neutral "unavailable" state.
        $shopClosed = (bool) app(\App\Services\OwnerStandingService::class)->marketplaceBlock((int) $owner->user_id);

        // Query products by owner.id
        $products = Product::where('owner_user_id', $owner->id)
        ->when($shopClosed, fn ($q) => $q->whereRaw('1 = 0'))
        ->when($request->category, function ($query) use ($request) {
            return $query->where('category', $request->category);
        })
        ->when($request->type, function ($query) use ($request) {
            return $query->where('type', $request->type);
        })
        ->paginate(12)
        ->appends($request->only('category', 'type'));

        return view('tenant.products.index', compact('products', 'categories', 'shopClosed'));
    }

    //show products in single product page
    public function show($id){
        $product = Product::findOrFail($id);
        // Only the tenant's own landlord's shop, and only while it's open.
        $sellerUserId = (int) Owner::where('id', $product->owner_user_id)->value('user_id');
        if ($sellerUserId !== (int) Auth::user()->owner_user_id
            || app(\App\Services\OwnerStandingService::class)->marketplaceBlock($sellerUserId)) {
            return redirect()->route('tenant.product.index');
        }
        return view('tenant.products.show', compact('product'));
    }

    //Product payment page controller
    public function pay(){
        $data['pageTitle'] = __('Products Pay');

        $data['navMarketPlaceMMActiveClass'] = 'mm-active';
        $data['navMarketPlaceActiveClass'] = 'active';
        $data['gateways'] = $this->gatewayService->getActiveAll(auth()->user()->owner_user_id);
        $data['banks'] = $this->gatewayService->getActiveBanks();
        // (Marketplace orders always pay the platform account — the owner's own accounts aren't used.)
        $data['mpesaAccounts'] = collect();
        if (app(\App\Services\OwnerStandingService::class)->marketplaceBlock((int) auth()->user()->owner_user_id)) {
            return redirect()->route('tenant.product.index');
        }
        return view('tenant.products.pay', $data);
    }

    public function receipt($id)
    {
        $order = ProductOrder::where('user_id', auth()->id())
            ->with(['orderItems.product', 'gateway'])
            ->findOrFail($id);
    
        return view('tenant.products.order.receipt', compact('order'));
    }

    /**
     * The plan's listing cap (Package max_marketplace_listings; 0 = unlimited, which every catalogue plan
     * uses today: we earn on each sale, not per listing). Enforced HERE so an admin setting a cap gets what
     * the plan card promises ("Up to N listings"). A lapsed owner is held to the Free plan's cap, the
     * same rule as the commission rate. Returns [cap, used].
     */
    public static function listingCap(int $ownerUserId): array
    {
        $current = ownerCurrentPackage($ownerUserId);
        $package = $current ? \App\Models\Package::find($current->package_id) : defaultFreePackage();
        $ownerId = Owner::where('user_id', $ownerUserId)->value('id');

        return [(int) ($package?->max_marketplace_listings ?? 0), $ownerId ? Product::where('owner_user_id', $ownerId)->count() : 0];
    }

    /** Adding one more listing only (editing an existing one is never capped). */
    private function listingCapMessage(): ?string
    {
        [$cap, $used] = self::listingCap((int) Auth::id());

        return $cap > 0 && $used >= $cap
            ? __('Your plan allows :max listings and you have :used. Remove one, or upgrade to add more.', ['max' => $cap, 'used' => $used])
            : null;
    }

    /** Why this owner can't list or edit products right now (suspended or paused), or null. */
    private function sellingBlockedMessage(): ?string
    {
        return match (app(\App\Services\OwnerStandingService::class)->marketplaceBlock((int) Auth::id())) {
            'suspended' => __('Your marketplace is suspended, so products can\'t be added or changed. See the reason on your Marketplace page; to appeal, open a support ticket.'),
            'paused'    => __('Your marketplace is paused because your plan wasn\'t renewed. Renew or switch plan to add or change products.'),
            default     => null,
        };
    }
}
