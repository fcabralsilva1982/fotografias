<?php

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/funcoes.php';

iniciarSessaoAplicacao();
enviarCabecalhosSegurancaAplicacao();

if (!aplicacaoAutenticada()) {
    http_response_code(403);
    exit;
}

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

if (!caminhoPermitidoAplicacao($caminho, 'file') || !file_exists($caminho) || !is_readable($caminho)) {
    exit;
}

$info = getimagesize($caminho);
if (!$info || !isset($info['mime'])) {
    exit;
}

$tamanho = filesize($caminho);
if ($tamanho === false) {
    exit;
}

header('Content-Type: ' . $info['mime']);
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Content-Length: ' . (string) $tamanho);

readfile($caminho);
