<?php

namespace App\Services;

class DatosAgrupados
{
    /**
     * Agrupa valores en clases, igual que en clase:
     * amplitud de clase = rango / k (SIN redondear, puede tener decimales),
     * límites indicados = [li, ls] donde ls = límite de clase superior - 1
     * (la última clase termina en el dato máximo), límites reales = ±0.5,
     * punto medio = (lím. inf. + lím. sup.) / 2.
     */
    public static function calcular(array $valores, int $kPedido = 6): ?array
    {
        $valores = array_values(array_map('floatval', $valores));
        sort($valores);
        $n = count($valores);
        if ($n < 2) return null;

        $min = $valores[0];
        $max = $valores[$n - 1];
        $rango = $max - $min;
        if ($rango == 0) return null;

        $k = $kPedido;
        $amp = $rango / $k; // sin redondear (ej. 423 / 6 = 70.5)

        // Evita errores de punto flotante tipo 70.49999999
        $r = fn ($x) => round($x, 6);
        // Texto para "clase": quita ceros sobrantes (70.50 -> 70.5, 69.00 -> 69)
        $txt = fn ($x) => rtrim(rtrim(number_format($x, 2, '.', ''), '0'), '.');

        // Trunca a 2 decimales SIN redondear (66.666 -> 66.66)
        $trunc = fn ($x) => floor($x * 100 + 1e-7) / 100;

        $clases = [];
        $acumMenos = 0;
        $acumRel = 0.0; // suma de frecuencias relativas ya truncadas
        $sumXF = 0.0;
        $sumX2F = 0.0;

        for ($i = 0; $i < $k; $i++) {
            $ultima = $i === $k - 1;

            $ini = $r($min + $i * $amp);        // límite de clase inferior
            $fin = $r($min + ($i + 1) * $amp);  // límite de clase superior

            $li = $ini;
            $ls = $ultima ? $max : $r($fin - 1); // la última clase llega hasta el máximo

            // Se clasifica con [ini, fin); la última clase es cerrada [ini, fin]
            $fi = count(array_filter(
                $valores,
                fn ($v) => $v >= $ini && ($ultima ? $v <= $fin : $v < $fin)
            ));

            $xi = ($li + $ls) / 2;
            $masDe = $n - $acumMenos;
            $acumMenos += $fi;

            $fr = $trunc($fi * 100 / $n);
            $acumRel = round($acumRel + $fr, 2);

            $clases[] = [
                'li' => $li, 'ls' => $ls,
                'inter_sup' => $fin,
                'real_inf' => $li - 0.5, 'real_sup' => $ls + 0.5,
                'xi' => $xi, 'fi' => $fi,
                'fr' => $fr,
                'menos_abs' => $acumMenos, 'menos_rel' => $acumRel,
                'mas_abs' => $masDe, 'mas_rel' => 0.0, // se calcula abajo: 100 - «menos de» de la clase anterior
                'xi2' => $xi ** 2,
                'xifi' => $xi * $fi,
                'x2fi' => ($xi ** 2) * $fi,
            ];

            $sumXF += $xi * $fi;
            $sumX2F += ($xi ** 2) * $fi;
        }

        // Total de frecuencias relativas: si la suma de los valores truncados
        // tiene decimal >= 0.95 (ej. 99.97) se completa a 100; si no, se deja la suma.
        $sumaFr = round(array_sum(array_column($clases, 'fr')), 2);
        $decFr = $sumaFr - floor($sumaFr);
        $frTotal = ($decFr >= 0.95 - 1e-9) ? ceil($sumaFr) : $sumaFr;
        $clases[count($clases) - 1]['menos_rel'] = $frTotal; // última acumulada «menos de»

        // ACUM «más de» relativa: 100 - acumulada «menos de» de la clase anterior
        foreach ($clases as $i => $c) {
            $clases[$i]['mas_rel'] = $i === 0 ? 100 : round(100 - $clases[$i - 1]['menos_rel'], 2);
        }

        $media = $sumXF / $n;
        $varianza = ($sumX2F - ($sumXF ** 2) / $n) / ($n - 1); // muestral, como en clase
        $desv = sqrt($varianza);
        $cv = $media != 0 ? $desv / $media * 100 : null;

        // ---- Mediana: Me = Li + ((n/2 - F_ant) / f) * A ----
        $mitad = $n / 2;
        $mediana = null;
        $medianaInfo = null;
        foreach ($clases as $c) {
            if ($c['menos_abs'] >= $mitad) {
                $ancho = $c['real_sup'] - $c['real_inf'];
                $fAnt = $c['menos_abs'] - $c['fi'];
                $mediana = $c['real_inf'] + (($mitad - $fAnt) / $c['fi']) * $ancho;
                $medianaInfo = [
                    'clase' => $txt($c['li']) . ' – ' . $txt($c['ls']),
                    'li' => $c['real_inf'], 'n2' => $mitad,
                    'f_ant' => $fAnt, 'fi' => $c['fi'], 'ancho' => $ancho,
                ];
                break;
            }
        }

        // ---- Moda: Mo = Li + (d1 / (d1 + d2)) * A ----
        // Si hay varias clases con la frecuencia máxima, se calcula una moda por cada una.
        $maxF = max(array_column($clases, 'fi'));
        $ultimo = count($clases) - 1;
        $modas = [];
        foreach ($clases as $idx => $c) {
            if ($c['fi'] !== $maxF) continue;

            $prev = $idx > 0 ? $clases[$idx - 1]['fi'] : 0;
            $next = $idx < $ultimo ? $clases[$idx + 1]['fi'] : 0;
            $d1 = $c['fi'] - $prev;
            $d2 = $c['fi'] - $next;
            if ($d1 + $d2 === 0) continue; // sin moda definida en esta clase

            $ancho = $c['real_sup'] - $c['real_inf'];
            $modas[] = [
                'clase' => $txt($c['li']) . ' – ' . $txt($c['ls']),
                'li' => $c['real_inf'], 'd1' => $d1, 'd2' => $d2, 'ancho' => $ancho,
                'moda' => $c['real_inf'] + ($d1 / ($d1 + $d2)) * $ancho,
            ];
        }

        return [
            'valores' => $valores, 'n' => $n,
            'min' => $min, 'max' => $max, 'rango' => $rango,
            'k_pedido' => $kPedido, 'k' => $k, 'amp' => $amp,
            'clases' => $clases, 'fr_total' => $frTotal,
            'sum_xf' => $sumXF, 'sum_x2f' => $sumX2F,
            'media' => $media, 'varianza' => $varianza, 'desv' => $desv, 'cv' => $cv,
            'mediana' => $mediana, 'mediana_info' => $medianaInfo,
            'modas' => $modas,
        ];
    }
}
