<?php

session_start();

if (!isset($_GET['img'])) {
    exit;
}

$caminho = $_GET['img'];

$grupos = $_SESSION['grupos'] ?? [];
$permitidos = [];

foreach ($grupos as $original => $similares) {
    $permitidos[$original] = true;
    foreach ($similares as $s) {
        if (isset($s['arquivo'])) {
            $permitidos[$s['arquivo']] = true;
        }
    }
}

$permitidosLote = $_SESSION['preview_lote_permitidos'] ?? [];
if (is_array($permitidosLote)) {
    foreach ($permitidosLote as $caminhoPermitido => $ativo) {
        if ($ativo) {
            $permitidos[$caminhoPermitido] = true;
        }
    }
}

if (!isset($permitidos[$caminho])) {
    exit;
}

// segurança básica
if (!file_exists($caminho)) {
    exit;
}

// detectar tipo da imagem
$info = getimagesize($caminho);
if (!$info || !isset($info['mime'])) {
    exit;
}
header("Content-Type: " . $info['mime']);

// exibir imagem
readfile($caminho);