<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseOrder extends Model
{
    protected $primaryKey = 'po_id';

    protected $fillable = [
        'supplier_id',
        'po_date',
        'status',
        'notes',
    ];

    /**
     * Indonesian display labels; the stored status values stay in English.
     *
     * @var array<string, string>
     */
    public const STATUS_LABELS = [
        'Pending' => 'Menunggu',
        'Ordered' => 'Dipesan',
        'Completed' => 'Selesai',
    ];

    public static function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[$status] ?? (string) $status;
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplier_id', 'id');
    }

    public function details()
    {
        return $this->hasMany(PurchaseOrderDetail::class, 'po_id');
    }
}
