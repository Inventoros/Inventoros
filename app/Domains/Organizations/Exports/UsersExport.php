<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Exports;

use App\Domains\Organizations\Models\User;
use App\Support\SpreadsheetSafety;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Export class for generating user data Excel files.
 *
 * Handles exporting user data with optional filtering by role and status.
 */
final class UsersExport implements FromQuery, WithHeadings, WithMapping, WithStyles
{
    /**
     * The organization ID to filter users by.
     *
     * @var int
     */
    protected $organizationId;

    /**
     * Filters to apply to the export query.
     *
     * @var array
     */
    protected $filters;

    /**
     * Create a new export instance.
     *
     * @param  int  $organizationId  The organization to export users from
     * @param  array  $filters  Optional filters (role_id)
     */
    public function __construct($organizationId, array $filters = [])
    {
        $this->organizationId = $organizationId;
        $this->filters = $filters;
    }

    /**
     * Query for users to export
     */
    public function query(): Builder
    {
        $query = User::query()
            ->with(['roles'])
            ->forOrganization($this->organizationId);

        // Apply filters
        if (! empty($this->filters['role_id'])) {
            $query->whereHas('roles', function ($q) {
                $q->where('roles.id', $this->filters['role_id']);
            });
        }

        // The writer continues each page after the last row it read, so the
        // order ends in the id and uses columns that do not change once a row
        // exists: then rows added or deleted during an export cannot make it
        // skip or repeat another.
        return $query->orderBy('created_at', 'desc')->orderBy('id', 'desc');
    }

    /**
     * Define the column headings
     */
    public function headings(): array
    {
        return [
            'ID',
            'Name',
            'Email',
            'Roles',
            'Email Verified',
            'Created At',
            // Base role (member/manager/admin). With Name, Email and Roles this
            // makes the export re-importable. Passwords are never exported.
            'Role',
        ];
    }

    /**
     * Map each user to the export format
     */
    public function map($user): array
    {
        return SpreadsheetSafety::neutraliseRow([
            $user->id,
            $user->name,
            $user->email,
            $user->roles->pluck('name')->implode(', '),
            $user->email_verified_at ? 'Yes' : 'No',
            $user->created_at->format('Y-m-d H:i:s'),
            $user->role,
        ]);
    }

    /**
     * Style the worksheet
     */
    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }
}
