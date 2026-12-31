<?php

declare(strict_types=1);

namespace App\GraphQL\Mutations;

use App\Domains\Catalog\Models\Product;
use App\Domains\Catalog\Models\ProductCategory;
use App\Domains\Catalog\Services\ProductService;
use App\Domains\Platform\Exceptions\InvalidStateException;
use App\Domains\Stock\Models\ProductLocation;
use App\GraphQL\Concerns\RequiresPermissions;
use App\GraphQL\Support\OrganizationExists;
use App\Http\Requests\Concerns\ValidatesProductSuppliers;
use GraphQL\Error\Error;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\Rule;
use Rebing\GraphQL\Support\Facades\GraphQL;
use Rebing\GraphQL\Support\Mutation;

class UpdateProductMutation extends Mutation
{
    use RequiresPermissions;

    /**
     * The REST route's gate; enforced (with the token's abilities) before
     * the resolver runs. See EnforcePermissions.
     */
    protected function permissions(): array
    {
        return ['edit_products'];
    }

    use ValidatesProductSuppliers;

    protected $attributes = [
        'name' => 'updateProduct',
        'description' => 'Update an existing product',
    ];

    public function type(): Type
    {
        return GraphQL::type('Product');
    }

    public function args(): array
    {
        return [
            'id' => [
                'type' => Type::nonNull(Type::int()),
                'description' => 'The ID of the product to update',
                'rules' => ['required', 'integer'],
            ],
            'sku' => [
                'type' => Type::string(),
                'description' => 'Stock keeping unit',
                'rules' => ['sometimes', 'string', 'max:255'],
            ],
            'name' => [
                'type' => Type::string(),
                'description' => 'Product name',
                'rules' => ['sometimes', 'string', 'max:255'],
            ],
            'description' => [
                'type' => Type::string(),
                'description' => 'Product description',
                'rules' => ['nullable', 'string', 'max:5000'],
            ],
            'price' => [
                'type' => Type::float(),
                'description' => 'Product base price',
                'rules' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            ],
            'selling_price' => [
                'type' => Type::float(),
                'description' => 'Selling price',
                'rules' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            ],
            'purchase_price' => [
                'type' => Type::float(),
                'description' => 'Purchase/cost price',
                'rules' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            ],
            'tax_rate' => [
                'type' => Type::float(),
                'description' => 'Tax rate in percent the product is sold at (0-100); prices stay net of it. Null clears it',
                'rules' => ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:100'],
            ],
            'currency' => [
                'type' => Type::string(),
                'description' => 'Currency code',
                'rules' => ['nullable', 'string', 'max:3'],
            ],
            'stock' => [
                'type' => Type::int(),
                'description' => 'Not accepted: on-hand stock changes only through a stock adjustment (createStockAdjustment). Sending it is a validation error.',
                'rules' => ['prohibited'],
            ],
            'min_stock' => [
                'type' => Type::int(),
                'description' => 'Minimum stock threshold',
                'rules' => ['nullable', 'integer', 'min:0'],
            ],
            'max_stock' => [
                'type' => Type::int(),
                'description' => 'Maximum stock level',
                'rules' => ['nullable', 'integer', 'min:0'],
            ],
            'barcode' => [
                'type' => Type::string(),
                'description' => 'Barcode value',
                'rules' => ['nullable', 'string', 'max:255'],
            ],
            'notes' => [
                'type' => Type::string(),
                'description' => 'Additional notes',
                'rules' => ['nullable', 'string', 'max:5000'],
            ],
            'category_id' => [
                'type' => Type::int(),
                'description' => 'Category ID',
                'rules' => ['nullable', 'integer', OrganizationExists::rule('product_categories')],
            ],
            'location_id' => [
                'type' => Type::int(),
                'description' => 'Location ID',
                'rules' => ['nullable', 'integer', OrganizationExists::rule('product_locations')],
            ],
            'is_active' => [
                'type' => Type::boolean(),
                'description' => 'Whether the product is active',
                'rules' => ['nullable', 'boolean'],
            ],
            'tracking_type' => [
                'type' => Type::string(),
                'description' => 'Tracking type: none, batch, or serial. Cannot change while the product has stock or serial or batch records.',
                'rules' => ['sometimes', 'required', 'string', 'in:none,batch,serial'],
            ],
            'verify_serial_scan' => [
                'type' => Type::string(),
                'description' => 'Whether Verify at the scan station asks for the serial of a serial-tracked product: required, optional (its plain barcode is accepted too), or null (required)',
                'rules' => ['nullable', 'string', 'in:required,optional'],
            ],
            'suppliers' => [
                'type' => Type::listOf(Type::nonNull(GraphQL::type('ProductSupplierInput'))),
                'description' => 'Supplier links. When sent, replaces the product\'s links (an empty list removes them); omit to leave them unchanged.',
            ],
        ];
    }

    /**
     * The same suppliers[] rules as the web and REST product surfaces:
     * org-scoped supplier ids, at most one primary, no duplicates.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function rules(array $args = []): array
    {
        $organizationId = (int) auth()->user()?->organization_id;

        return [
            'stock' => ['prohibited'],
            // Unique in the organization, as on the web and REST surfaces.
            'sku' => ['sometimes', 'string', 'max:255', Rule::unique('products', 'sku')
                ->where('organization_id', $organizationId)
                ->ignore(is_numeric($args['id'] ?? null) ? (int) $args['id'] : null)],
        ] + $this->productSupplierRules($organizationId);
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, string>
     */
    public function validationErrorMessages(array $args = []): array
    {
        return ['stock.prohibited' => ProductService::STOCK_EDIT_MESSAGE];
    }

    public function resolve($root, array $args, $context, ResolveInfo $resolveInfo)
    {
        $user = auth()->user();
        if (! $user->hasPermission('edit_products')) {
            throw new AuthorizationException('Unauthorized');
        }

        $organizationId = $user->organization_id;

        $product = Product::forOrganization($organizationId)->find($args['id']);

        if (! $product) {
            throw new Error('Product not found');
        }

        if (isset($args['category_id']) && ! ProductCategory::query()
            ->whereKey($args['category_id'])
            ->where('organization_id', $user->organization_id)
            ->exists()) {
            throw new Error('Category not found');
        }

        if (isset($args['location_id']) && ! ProductLocation::query()
            ->whereKey($args['location_id'])
            ->where('organization_id', $user->organization_id)
            ->exists()) {
            throw new Error('Location not found');
        }

        $updateData = collect($args)->except(['id'])->toArray();
        // Route through the shared ProductService for consistent handling
        // (currency normalisation, and variants left untouched when omitted).
        try {
            $product = app(ProductService::class)->update($product, $updateData);
        } catch (InvalidStateException $e) {
            throw new Error($e->getMessage());
        }
        $product->load(['category', 'location']);

        return $product;
    }
}
