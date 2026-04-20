<?php

define('DHASH_CACHE_ARQUIVO', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'fotografias_dhash_cache.json');

function carregarCacheHashes() {
    if (!file_exists(DHASH_CACHE_ARQUIVO)) {
        return [];
    }
    $json = @file_get_contents(DHASH_CACHE_ARQUIVO);
    if ($json === false || $json === '') {
        return [];
    }
    $dados = @json_decode($json, true);
    return is_array($dados) ? $dados : [];
}

function salvarCacheHashes(array $cache) {
    $json = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        return;
    }
    @file_put_contents(DHASH_CACHE_ARQUIVO, $json, LOCK_EX);
}

function chaveCache($caminho) {
    $mtime = @filemtime($caminho);
    $size  = @filesize($caminho);
    return $caminho . '|' . (int) $mtime . '|' . (int) $size;
}

function gerarHashesComCache(array $arquivos, &$cache) {
    $hashes   = [];
    $alterado = false;

    foreach ($arquivos as $arquivo) {
        $chave = chaveCache($arquivo);
        if (isset($cache[$chave])) {
            $hashes[$arquivo] = $cache[$chave];
            continue;
        }
        $hash = gerarDHash($arquivo);
        if ($hash) {
            $hashes[$arquivo]  = $hash;
            $cache[$chave]     = $hash;
            $alterado          = true;
        }
    }

    if ($alterado) {
        // Manter somente chaves dos arquivos atuais para evitar crescimento infinito
        $chavesAtuais = [];
        foreach ($arquivos as $arquivo) {
            $chavesAtuais[chaveCache($arquivo)] = true;
        }
        $cache = array_intersect_key($cache, $chavesAtuais);
        salvarCacheHashes($cache);
    }

    return $hashes;
}

function carregarImagemParaGD($caminho) {
    if (!is_string($caminho) || $caminho === '' || !file_exists($caminho) || !is_file($caminho) || !is_readable($caminho)) {
        return null;
    }

    $info = getimagesize($caminho);
    if (!$info || !isset($info['mime'])) {
        return null;
    }

    $mime = strtolower((string) $info['mime']);

    if (($mime === 'image/jpeg' || $mime === 'image/jpg') && function_exists('imagecreatefromjpeg')) {
        $img = @imagecreatefromjpeg($caminho);
        return $img ?: null;
    }

    if ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
        $img = @imagecreatefrompng($caminho);
        return $img ?: null;
    }

    if ($mime === 'image/gif' && function_exists('imagecreatefromgif')) {
        $img = @imagecreatefromgif($caminho);
        return $img ?: null;
    }

    if (($mime === 'image/bmp' || $mime === 'image/x-ms-bmp' || $mime === 'image/x-windows-bmp') && function_exists('imagecreatefrombmp')) {
        $img = @imagecreatefrombmp($caminho);
        return $img ?: null;
    }

    if ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $img = @imagecreatefromwebp($caminho);
        return $img ?: null;
    }

    $conteudo = @file_get_contents($caminho);
    if ($conteudo === false || $conteudo === '') {
        return null;
    }

    $img = @imagecreatefromstring($conteudo);
    return $img ?: null;
}

function gerarDHash($caminho) {
    $img = carregarImagemParaGD($caminho);
    if (!$img) {
        return null;
    }

    $resized = imagecreatetruecolor(9, 8);
    imagecopyresampled($resized, $img, 0, 0, 0, 0, 9, 8, imagesx($img), imagesy($img));

    $hash = '';

    for ($y = 0; $y < 8; $y++) {
        for ($x = 0; $x < 8; $x++) {

            $pixel1 = imagecolorat($resized, $x, $y);
            $pixel2 = imagecolorat($resized, $x+1, $y);

            $gray1 = (($pixel1 >> 16) & 0xFF) * 0.3 + (($pixel1 >> 8) & 0xFF) * 0.59 + ($pixel1 & 0xFF) * 0.11;
            $gray2 = (($pixel2 >> 16) & 0xFF) * 0.3 + (($pixel2 >> 8) & 0xFF) * 0.59 + ($pixel2 & 0xFF) * 0.11;

            $hash .= ($gray1 > $gray2) ? '1' : '0';
        }
    }

    imagedestroy($img);
    imagedestroy($resized);

    return $hash;
}

function listarImagensRecursivamente($diretorio, $extensoesPermitidas = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp']) {
    if (!is_dir($diretorio)) {
        return [];
    }

    $extensoesNormalizadas = [];
    foreach ($extensoesPermitidas as $extensao) {
        if (!is_string($extensao)) {
            continue;
        }
        $extensao = strtolower(trim($extensao));
        if ($extensao !== '') {
            $extensoesNormalizadas[$extensao] = true;
        }
    }

    if (empty($extensoesNormalizadas)) {
        return [];
    }

    $arquivos = [];

    try {
        $iterador = new DirectoryIterator($diretorio);
    } catch (UnexpectedValueException $e) {
        return [];
    }

    foreach ($iterador as $item) {
        if (!$item->isFile()) {
            continue;
        }

        $extensaoArquivo = strtolower(pathinfo($item->getFilename(), PATHINFO_EXTENSION));
        if (!isset($extensoesNormalizadas[$extensaoArquivo])) {
            continue;
        }

        $arquivos[] = $item->getPathname();
    }

    sort($arquivos, SORT_NATURAL | SORT_FLAG_CASE);

    return $arquivos;
}

function calcularQuantidadeBandas($threshold, $tamanhoHash = 64) {
    $threshold = max(0, (int) $threshold);
    $tamanhoHash = max(1, (int) $tamanhoHash);

    return min($tamanhoHash, $threshold + 1);
}

function dividirHashEmBandas($hash, $quantidadeBandas) {
    $hash = (string) $hash;
    $tamanhoHash = strlen($hash);
    if ($tamanhoHash === 0) {
        return [];
    }

    $quantidadeBandas = max(1, min((int) $quantidadeBandas, $tamanhoHash));

    $tamanhoBase = intdiv($tamanhoHash, $quantidadeBandas);
    $resto = $tamanhoHash % $quantidadeBandas;

    $bandas = [];
    $offset = 0;
    for ($i = 0; $i < $quantidadeBandas; $i++) {
        $tamanhoAtual = $tamanhoBase + ($i < $resto ? 1 : 0);
        $bandas[$i] = substr($hash, $offset, $tamanhoAtual);
        $offset += $tamanhoAtual;
    }

    return $bandas;
}

function distanciaHamming($hash1, $hash2) {
    $dist = 0;
    for ($i = 0; $i < strlen($hash1); $i++) {
        if ($hash1[$i] !== $hash2[$i]) {
            $dist++;
        }
    }
    return $dist;
}

function formatarBytes($bytes) {
    if ($bytes <= 0) {
        return '0 B';
    }

    $unidades = ['B', 'KB', 'MB', 'GB', 'TB'];
    $potencia = (int) floor(log($bytes, 1024));
    $potencia = min($potencia, count($unidades) - 1);

    $valor = $bytes / (1024 ** $potencia);

    return number_format($valor, 2, ',', '.') . ' ' . $unidades[$potencia];
}

function obterInfoImagem($caminho) {
    $info = [
        'nome' => basename($caminho),
        'caminho' => $caminho,
        'mime' => '-',
        'resolucao' => '-',
        'tamanho' => '-',
        'tamanho_bytes' => 0,
        'modificado_em' => '-',
        'modificado_ts' => 0,
    ];

    if (!file_exists($caminho)) {
        return $info;
    }

    $tamanhoBytes = filesize($caminho);
    if ($tamanhoBytes !== false) {
        $info['tamanho_bytes'] = (int) $tamanhoBytes;
        $info['tamanho'] = formatarBytes($tamanhoBytes);
    }

    $mtime = filemtime($caminho);
    if ($mtime !== false) {
        $info['modificado_ts'] = (int) $mtime;
        $info['modificado_em'] = date('d/m/Y H:i:s', $mtime);
    }

    $dimensoes = getimagesize($caminho);
    if ($dimensoes && isset($dimensoes[0], $dimensoes[1])) {
        $info['resolucao'] = $dimensoes[0] . ' x ' . $dimensoes[1];
        if (isset($dimensoes['mime'])) {
            $info['mime'] = $dimensoes['mime'];
        }
    }

    return $info;
}

function compactarImagem($caminho, $qualidadeJpeg = 92, $qualidadeWebp = 90, $nivelPng = 9) {
    $resultado = [
        'status' => 'falha',
        'economia_bytes' => 0,
    ];

    if (!is_string($caminho) || $caminho === '' || !file_exists($caminho) || !is_file($caminho) || !is_writable($caminho)) {
        return $resultado;
    }

    $info = getimagesize($caminho);
    if (!$info || !isset($info['mime'])) {
        return $resultado;
    }

    $mime = strtolower((string) $info['mime']);
    $tamanhoAntes = filesize($caminho);
    if ($tamanhoAntes === false) {
        return $resultado;
    }

    $img = carregarImagemParaGD($caminho);
    if (!$img) {
        return $resultado;
    }

    $tmp = $caminho . '.tmp_compact';
    $salvou = false;

    if ($mime === 'image/jpeg' || $mime === 'image/jpg') {
        $salvou = imagejpeg($img, $tmp, max(1, min(100, (int) $qualidadeJpeg)));
    } elseif ($mime === 'image/png') {
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $salvou = imagepng($img, $tmp, max(0, min(9, (int) $nivelPng)), PNG_ALL_FILTERS);
    } elseif ($mime === 'image/gif' && function_exists('imagegif')) {
        $salvou = imagegif($img, $tmp);
    } elseif (($mime === 'image/bmp' || $mime === 'image/x-ms-bmp' || $mime === 'image/x-windows-bmp') && function_exists('imagebmp')) {
        $salvou = imagebmp($img, $tmp);
    } elseif ($mime === 'image/webp' && function_exists('imagewebp')) {
        $salvou = imagewebp($img, $tmp, max(1, min(100, (int) $qualidadeWebp)));
    }

    imagedestroy($img);

    if (!$salvou || !file_exists($tmp)) {
        if (file_exists($tmp)) {
            unlink($tmp);
        }
        return $resultado;
    }

    $tamanhoDepois = filesize($tmp);
    if ($tamanhoDepois === false || $tamanhoDepois <= 0) {
        unlink($tmp);
        return $resultado;
    }

    if ($tamanhoDepois >= $tamanhoAntes) {
        unlink($tmp);
        $resultado['status'] = 'sem_ganho';
        return $resultado;
    }

    if (!rename($tmp, $caminho)) {
        unlink($tmp);
        return $resultado;
    }

    $resultado['status'] = 'compactada';
    $resultado['economia_bytes'] = (int) ($tamanhoAntes - $tamanhoDepois);

    return $resultado;
}