<?php
namespace App\Services;

use RuntimeException;

class BrazilianDocument
{
    public static function normalize(?string $value): string
    {
        $d = preg_replace('/\D/', '', $value ?? '');
        if (!in_array(strlen($d), [11, 14], true) || preg_match('/^(\d)\1+$/', $d)) {
            throw new RuntimeException('Cadastre um CPF/CNPJ válido no cliente ANOAR antes de emitir a cobrança.');
        }
        $weights = strlen($d) === 11
            ? [[10,9,8,7,6,5,4,3,2], [11,10,9,8,7,6,5,4,3,2]]
            : [[5,4,3,2,9,8,7,6,5,4,3,2], [6,5,4,3,2,9,8,7,6,5,4,3,2]];
        foreach ($weights as $w) {
            $sum = 0;
            foreach ($w as $i => $weight) $sum += (int) $d[$i] * $weight;
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ($digit !== (int) $d[count($w)]) {
                throw new RuntimeException('CPF/CNPJ do cliente inválido. Corrija os dígitos verificadores no cadastro ANOAR.');
            }
        }
        return $d;
    }
}
