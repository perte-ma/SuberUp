<?php
// Calcola i grammi di alcol puro contenuti in un drink.
function gramsOfAlcohol($volumeMl, $abvPercent, $alcoholDensity = 0.789)
{
    return $volumeMl * ($abvPercent / 100) * $alcoholDensity;
}

// Formula di Watson per l'acqua corporea totale (TBW), alternativa al fattore r fisso di Widmark
function watsonTBW($weightKg, $heightCm, $age, $sex)
{
    $sex = strtoupper($sex);

    if ($sex == 'M') {
        return 2.447 - (0.09516 * $age) + (0.1074 * $heightCm) + (0.3362 * $weightKg);
    }
    if ($sex == 'F') {
        return -2.097 + (0.1069 * $heightCm) + (0.2466 * $weightKg);
    }
    return -1; // -1 IN CASO DI ERRORE
}

// Calcola il BAC (metodo Watson) di una serata processando i drink in $drinks uno alla volta
// in ordine cronologico, con un "pool" che decade nel tempo e si arricchisce a ogni drink
// invece di sommarli tutti in blocco
function bacWatsonSerata($drinks, $datainizio, $weightKg, $heightCm, $age, $sex, $eliminationRate = 0.15)
{
    $tbwLiters = watsonTBW($weightKg, $heightCm, $age, $sex);

    $pool = 0;
    $ultimoOrario = strtotime($datainizio);

    foreach ($drinks as $d) {
        $orarioDrink = strtotime($d['orario']);
        $oreTrascorse = ($orarioDrink - $ultimoOrario) / 3600;

        $pool = max(0, $pool - $eliminationRate * $oreTrascorse);
        $pool += gramsOfAlcohol($d['volume'], $d['gradazione']) / $tbwLiters;

        $ultimoOrario = $orarioDrink;
    }

    return ['pool' => $pool, 'ultimoOrario' => $ultimoOrario];
}

// Calcola l'orario stimato in cui il BAC di questa serata scendera' a 0.
// Si "aggiorna da sola" ogni volta che viene richiamata dopo aver aggiunto un drink, perche' ricalcola sempre da zero, non salva nulla.
function oraFineStimataSerata($drinks, $datainizio, $weightKg, $heightCm, $age, $sex, $eliminationRate = 0.15)
{
    $risultato = bacWatsonSerata($drinks, $datainizio, $weightKg, $heightCm, $age, $sex, $eliminationRate);

    $oreFinoAZero = $risultato['pool'] / $eliminationRate;
    return $risultato['ultimoOrario'] + ($oreFinoAZero * 3600);
}

// Genera i punti {time, bac} per il grafico, campionando ogni $intervalMin minuti.
// $drinks deve arrivare da $db->getDrinkDiSerata(), gia' ordinato per orario.
function chartPointsSerata($drinks, $weightKg, $heightCm, $age, $sex, $intervalMin = 10)
{
    if (empty($drinks)) {
        return [];
    }

    $tbwLiters = watsonTBW($weightKg, $heightCm, $age, $sex);
    $eliminationRate = 0.15;

    $start = strtotime($drinks[0]['orario']);
    $end = oraFineStimataSerata($drinks, $drinks[0]['orario'], $weightKg, $heightCm, $age, $sex);

    $points = [];
    $pool = 0;
    $ultimoOrario = $start;
    $prossimoDrink = 0;

    for ($t = $start; $t <= $end; $t += $intervalMin * 60) {
        while ($prossimoDrink < count($drinks) && strtotime($drinks[$prossimoDrink]['orario']) <= $t) {
            $orarioDrink = strtotime($drinks[$prossimoDrink]['orario']);
            $oreTrascorse = ($orarioDrink - $ultimoOrario) / 3600;

            $pool = max(0, $pool - $eliminationRate * $oreTrascorse);
            $pool += gramsOfAlcohol($drinks[$prossimoDrink]['volume'], $drinks[$prossimoDrink]['gradazione']) / $tbwLiters;

            $ultimoOrario = $orarioDrink;
            $prossimoDrink++;
        }

        $oreDaUltimo = ($t - $ultimoOrario) / 3600;
        $bacPunto = max(0, $pool - $eliminationRate * $oreDaUltimo);

        $points[] = ['time' => date('H:i', $t), 'bac' => round($bacPunto, 3)];
    }

    return $points;
}

// Calcola il BAC attuale di una serata aperta, facendo decadere il pool di bacWatsonSerata()
// dall'orario dell'ultimo drink ad ora; la chiude nel DB se il BAC e' gia' arrivato a 0
// (registrando l'orario stimato in cui e' successo, non il momento del controllo).
// Ritorna il BAC attuale (0 se la serata e' appena stata chiusa).
function currentSerataStatus($db, $serata, $user)
{
    $age = (new DateTime($user['data_nascita']))->diff(new DateTime())->y;
    $drinks = $db->getDrinkDiSerata($serata['idserata']);
    $eliminationRate = 0.15;

    $risultato = bacWatsonSerata($drinks, $serata['datainizio'], $user['peso'], $user['altezza'], $age, $user['sesso'], $eliminationRate);

    $oreTrascorse = (time() - $risultato['ultimoOrario']) / 3600;
    $bacAttuale = max(0, $risultato['pool'] - $eliminationRate * $oreTrascorse);

    if ($bacAttuale <= 0) {
        $oraFineStimata = $risultato['ultimoOrario'] + (($risultato['pool'] / $eliminationRate) * 3600);
        $db->chiudiSerata($serata['idserata'], date('Y-m-d H:i:s', $oraFineStimata));
        return 0.0;
    }

    return $bacAttuale;
}
?>