<?php

namespace App\Services\Ai\Proposals;

use InvalidArgumentException;

/**
 * Daftar jenis usulan yang dikenal, dicari lewat kunci yang tersimpan di tabel.
 */
class ProposalTypeRegistry
{
    /** @var list<class-string<ProposalType>> */
    private const TYPES = [
        RestockProposal::class,
    ];

    public function get(string $key): ProposalType
    {
        foreach (self::TYPES as $class) {
            $type = new $class;

            if ($type->key() === $key) {
                return $type;
            }
        }

        throw new InvalidArgumentException("Jenis usulan AI tidak dikenal: {$key}");
    }
}
