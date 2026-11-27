<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\Concerns\HasBuktiTf;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Buku kasbon karyawan: 'kasbon' (uang dicairkan) atau 'potongan' (dipotong dari
 * gaji / uang jalan saat keuangan membayar). Lihat EmployeeAdvanceService.
 */
class EmployeeAdvanceEntry extends Model
{
    use BelongsToCompany;
    use HasBuktiTf;

    public const JENIS = ['kasbon' => 'Kasbon', 'potongan' => 'Potongan'];

    protected $fillable = [
        'company_id', 'employee_id', 'jenis', 'tanggal', 'amount', 'keterangan',
        'cash_account_id', 'journal_entry_id', 'source_type', 'source_id', 'bukti_tf_path', 'created_by',
    ];

    protected $casts = [
        'tanggal' => 'date',
        'amount'  => 'integer',
    ];

    public function employee(): BelongsTo { return $this->belongsTo(Employee::class); }
    public function cashAccount(): BelongsTo { return $this->belongsTo(Account::class, 'cash_account_id'); }
    public function journalEntry(): BelongsTo { return $this->belongsTo(JournalEntry::class); }

    public function isKasbon(): bool { return $this->jenis === 'kasbon'; }
}
