<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\ProductCategory;

use App\Domains\Catalog\Models\ProductCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates a product category update via the REST API. Rules unchanged from
 * Api\ProductCategoryController::update (name is `sometimes`).
 */
final class UpdateProductCategoryRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $organizationId = $this->user()->organization_id;

        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'parent_id' => ['nullable', 'integer', Rule::exists('product_categories', 'id')->where('organization_id', $organizationId), $this->notInOwnSubtree(...)],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    /**
     * A category cannot sit under itself or one of its own descendants: the
     * loop would leave the whole branch with no root, so it would drop out
     * of every category tree.
     */
    private function notInOwnSubtree(string $attribute, mixed $value, \Closure $fail): void
    {
        $category = $this->route('category');
        if (! $category instanceof ProductCategory || ! is_numeric($value)) {
            return;
        }

        $seen = [];
        $id = (int) $value;
        while ($id !== 0 && ! isset($seen[$id])) {
            if ($id === (int) $category->id) {
                $fail('A category cannot be placed under itself or one of its subcategories.');

                return;
            }
            $seen[$id] = true;
            $id = (int) ProductCategory::withTrashed()->whereKey($id)->value('parent_id');
        }
    }
}
