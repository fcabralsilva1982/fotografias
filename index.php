<?php
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/funcoes.php';

iniciarSessaoAplicacao();
enviarCabecalhosSegurancaAplicacao();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION['csrf_token'];
$autenticacaoObrigatoria = autenticacaoAplicacaoAtiva();
$usuarioConfigurado = obterUsuarioLoginAplicacao();
$usuarioAtual = $_SESSION['usuario_autenticado'] ?? '';

$grupos = $_SESSION['grupos'] ?? [];
$diretorioAtual = $_SESSION['diretorio_analisado'] ?? '';
$thresholdAtual = $_SESSION['threshold_analisado'] ?? 5;
$abaAtiva = $_SESSION['aba_ativa'] ?? 'comparar';
$niveisCompactacaoPermitidos = ['leve', 'medio', 'alto'];
$nivelCompactacaoAtual = $_SESSION['compactacao_nivel'] ?? 'medio';
if (!in_array($nivelCompactacaoAtual, $niveisCompactacaoPermitidos, true)) {
    $nivelCompactacaoAtual = 'medio';
}

$filtroDistanciaAtual = isset($_SESSION['filtro_distancia']) ? (int) $_SESSION['filtro_distancia'] : (int) $thresholdAtual;
$filtroDistanciaAtual = max(0, min(64, $filtroDistanciaAtual));

$ordenacoesPermitidas = ['padrao', 'distancia_asc', 'tamanho_desc', 'tamanho_asc', 'data_desc', 'data_asc'];
$ordenacaoAtual = $_SESSION['ordenacao_cards'] ?? 'padrao';
if (!in_array($ordenacaoAtual, $ordenacoesPermitidas, true)) {
    $ordenacaoAtual = 'padrao';
}

function executarAnaliseDiretorio($dir, $threshold, $onEvento = null) {
    $emitir = function (array $evento) use ($onEvento) {
        if (is_callable($onEvento)) {
            $onEvento($evento);
        }
    };

    $arquivos = listarImagensRecursivamente($dir);
    $totalEncontrado = count($arquivos);

    $emitir([
        'type' => 'status',
        'mensagem' => 'Carregando cache de hashes...',
    ]);

    $cache = carregarCacheHashes();
    $hashesCache = 0;
    $hashesNovos = 0;

    // Verificar quantos já estão em cache para ajustar feedback
    foreach ($arquivos as $arquivo) {
        if (isset($cache[chaveCache($arquivo)])) {
            $hashesCache++;
        } else {
            $hashesNovos++;
        }
    }

    if ($hashesNovos > 0) {
        $emitir([
            'type' => 'status',
            'mensagem' => 'Hash: ' . $hashesCache . ' em cache, ' . $hashesNovos . ' novos para calcular...',
        ]);
    } else {
        $emitir([
            'type' => 'status',
            'mensagem' => 'Todos os ' . $hashesCache . ' hashes carregados do cache. Iniciando comparacao...',
        ]);
    }

    // Processar em lotes para emitir progresso durante hash de novos arquivos
    $hashes = [];
    $processados = 0;
    $lote = 20;
    $totalArquivos = count($arquivos);

    for ($offset = 0; $offset < $totalArquivos; $offset += $lote) {
        $fatia = array_slice($arquivos, $offset, $lote);
        $hashesLote = gerarHashesComCache($fatia, $cache);
        foreach ($hashesLote as $arq => $h) {
            $hashes[$arq] = $h;
        }
        $processados = min($offset + $lote, $totalArquivos);

        if ($totalArquivos > 0) {
            $progresso = (int) floor(($processados / $totalArquivos) * 60);
            $ultimoArquivo = end($fatia);
            $emitir([
                'type' => 'hash_file',
                'arquivo' => $ultimoArquivo !== false ? $ultimoArquivo : '',
                'processados' => $processados,
                'total' => $totalArquivos,
            ]);
            $emitir([
                'type' => 'progress',
                'percentual' => max(1, min(60, $progresso)),
                'fase' => 'hash',
                'processados' => $processados,
                'total' => $totalArquivos,
            ]);
        }
    }

    $grupos = [];
    $listaArquivos = array_keys($hashes);
    $total = count($listaArquivos);
    $usados = [];
    $cacheMetricasOriginal = [];
    $indiceBandas = [];
    $totalSimilares = 0;

    $quantidadeBandas = calcularQuantidadeBandas($threshold, 64);

    foreach ($listaArquivos as $indiceArquivo => $arquivoLista) {
        $bandas = dividirHashEmBandas($hashes[$arquivoLista], $quantidadeBandas);
        foreach ($bandas as $idxBanda => $valorBanda) {
            $indiceBandas[$idxBanda][$valorBanda][] = $indiceArquivo;
        }
    }

    $emitir([
        'type' => 'status',
        'mensagem' => 'Comparando imagens parecidas...',
    ]);

    for ($i = 0; $i < $total; $i++) {
        if (isset($usados[$i])) {
            continue;
        }

        $grupo = [];
        $img1 = $listaArquivos[$i];
        $hash1 = $hashes[$img1];
        $candidatos = [];
        $bandasImg1 = dividirHashEmBandas($hash1, $quantidadeBandas);

        foreach ($bandasImg1 as $idxBanda => $valorBanda) {
            if (!isset($indiceBandas[$idxBanda][$valorBanda])) {
                continue;
            }

            foreach ($indiceBandas[$idxBanda][$valorBanda] as $indiceCandidato) {
                if ($indiceCandidato <= $i || isset($usados[$indiceCandidato])) {
                    continue;
                }

                $candidatos[$indiceCandidato] = true;
            }
        }

        $emitir([
            'type' => 'compare_file',
            'arquivo' => $img1,
            'indice' => $i + 1,
            'total' => $total,
            'candidatos' => count($candidatos),
            'similares_encontradas' => $totalSimilares,
        ]);

        foreach (array_keys($candidatos) as $indiceCandidato) {
            $img2 = $listaArquivos[$indiceCandidato];
            $hash2 = $hashes[$img2];
            $dist = distanciaHamming($hash1, $hash2);

            if ($dist <= $threshold) {
                $grupo[] = [
                    'arquivo' => $img2,
                    'distancia' => $dist,
                ];
                $usados[$indiceCandidato] = true;
                $totalSimilares++;

                $emitir([
                    'type' => 'duplicate',
                    'original' => $img1,
                    'similar' => $img2,
                    'distancia' => $dist,
                ]);
            }
        }

        if (!empty($grupo)) {
            $participantes = [['arquivo' => $img1, 'distancia' => 0]];
            foreach ($grupo as $itemGrupo) {
                $participantes[] = $itemGrupo;
            }

            [$originalPreferencial, $grupoNormalizado] = selecionarOriginalPreferencial($participantes, $hashes, $cacheMetricasOriginal);
            if ($originalPreferencial !== null && !empty($grupoNormalizado)) {
                $grupos[$originalPreferencial] = $grupoNormalizado;
            }
            $usados[$i] = true;
        }

        if ($total > 0 && (($i + 1) % 8 === 0 || $i + 1 === $total)) {
            $progresso = 60 + (int) floor((($i + 1) / $total) * 40);
            $emitir([
                'type' => 'progress',
                'percentual' => max(60, min(100, $progresso)),
                'fase' => 'comparacao',
                'processados' => $i + 1,
                'total' => $total,
            ]);
        }
    }

    $emitir([
        'type' => 'summary',
        'total_lidas' => $totalEncontrado,
        'total_hashes' => count($hashes),
        'total_grupos' => count($grupos),
        'total_similares' => $totalSimilares,
    ]);

    return [
        'grupos' => $grupos,
        'total_encontrado' => $totalEncontrado,
        'total_similares' => $totalSimilares,
    ];
}

define('TAMANHO_LOTE_ANALISE', 300);
define('TAMANHO_LOTE_COMPACTACAO', 30);

function obterMetricasPrioridadeOriginal($caminho, array &$cacheMetricas) {
    if (isset($cacheMetricas[$caminho])) {
        return $cacheMetricas[$caminho];
    }

    $pixels = 0;
    $dimensoes = @getimagesize($caminho);
    if ($dimensoes && isset($dimensoes[0], $dimensoes[1])) {
        $pixels = (int) $dimensoes[0] * (int) $dimensoes[1];
    }

    $mtime = @filemtime($caminho);
    $mtime = $mtime !== false ? (int) $mtime : PHP_INT_MAX;

    $bytes = @filesize($caminho);
    $bytes = $bytes !== false ? (int) $bytes : 0;

    $cacheMetricas[$caminho] = [
        'pixels' => $pixels,
        'mtime' => $mtime,
        'bytes' => $bytes,
    ];

    return $cacheMetricas[$caminho];
}

function selecionarOriginalPreferencial(array $participantes, array $hashes, array &$cacheMetricas) {
    $distanciasBase = [];
    foreach ($participantes as $item) {
        if (!isset($item['arquivo']) || !is_string($item['arquivo'])) {
            continue;
        }

        $arquivo = $item['arquivo'];
        $dist = isset($item['distancia']) ? (int) $item['distancia'] : 0;

        if (!isset($distanciasBase[$arquivo]) || $dist < $distanciasBase[$arquivo]) {
            $distanciasBase[$arquivo] = $dist;
        }
    }

    $arquivos = array_keys($distanciasBase);
    if (empty($arquivos)) {
        return [null, []];
    }

    usort($arquivos, function ($a, $b) use (&$cacheMetricas) {
        $ma = obterMetricasPrioridadeOriginal($a, $cacheMetricas);
        $mb = obterMetricasPrioridadeOriginal($b, $cacheMetricas);

        if ($ma['pixels'] !== $mb['pixels']) {
            return $mb['pixels'] <=> $ma['pixels'];
        }

        if ($ma['mtime'] !== $mb['mtime']) {
            return $ma['mtime'] <=> $mb['mtime'];
        }

        if ($ma['bytes'] !== $mb['bytes']) {
            return $mb['bytes'] <=> $ma['bytes'];
        }

        return strcmp($a, $b);
    });

    $novoOriginal = $arquivos[0];
    $similares = [];

    foreach ($arquivos as $arquivo) {
        if ($arquivo === $novoOriginal) {
            continue;
        }

        $distancia = 0;
        if (isset($hashes[$novoOriginal], $hashes[$arquivo])) {
            $distancia = distanciaHamming($hashes[$novoOriginal], $hashes[$arquivo]);
        } elseif (isset($distanciasBase[$arquivo])) {
            $distancia = (int) $distanciasBase[$arquivo];
        }

        $similares[] = [
            'arquivo' => $arquivo,
            'distancia' => $distancia,
        ];
    }

    return [$novoOriginal, $similares];
}

function responderJsonAnalise(array $payload) {
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function definirFlash($mensagem, $tipo = 'info', $aba = 'comparar') {
    $tiposPermitidos = ['info', 'success', 'danger'];
    $abasPermitidas = ['comparar', 'compactar', 'config', 'renomear'];

    $_SESSION['flash'] = (string) $mensagem;
    $_SESSION['flash_tipo'] = in_array($tipo, $tiposPermitidos, true) ? $tipo : 'info';
    $_SESSION['flash_aba'] = in_array($aba, $abasPermitidas, true) ? $aba : 'comparar';
}

function normalizarDiretorioNavegacao($diretorio) {
    $diretorio = trim((string) $diretorio);
    if ($diretorio === '') {
        return '';
    }

    $diretorio = str_replace('/', DIRECTORY_SEPARATOR, $diretorio);
    $diretorio = preg_replace('#' . preg_quote(DIRECTORY_SEPARATOR, '#') . '+#', DIRECTORY_SEPARATOR, $diretorio);

    if (preg_match('/^[A-Za-z]:$/', $diretorio)) {
        $diretorio .= DIRECTORY_SEPARATOR;
    }

    return $diretorio;
}

function listarRaizesDisponiveis() {
    if (restricaoDiretoriosAtiva()) {
        return obterDiretoriosBasePermitidos();
    }

    $raizes = [];

    if (DIRECTORY_SEPARATOR === '\\') {
        foreach (range('A', 'Z') as $letra) {
            $raiz = $letra . ':\\';
            if (is_dir($raiz)) {
                $raizes[] = $raiz;
            }
        }
    } else {
        $raizes[] = DIRECTORY_SEPARATOR;
    }

    return $raizes;
}

function obterDiretorioPaiNavegacao($diretorio) {
    $diretorio = normalizarDiretorioNavegacao($diretorio);
    if ($diretorio === '') {
        return '';
    }

    $raizes = listarRaizesDisponiveis();
    if (in_array($diretorio, $raizes, true)) {
        return '';
    }

    $pai = dirname(rtrim($diretorio, '\\/'));
    if ($pai === '.' || $pai === $diretorio) {
        return '';
    }

    if (preg_match('/^[A-Za-z]:$/', $pai)) {
        $pai .= DIRECTORY_SEPARATOR;
    }

    return $pai;
}

function listarDiretoriosNavegacao($diretorio) {
    $diretorio = normalizarDiretorioNavegacao($diretorio);
    if ($diretorio === '') {
        $itens = [];
        foreach (listarRaizesDisponiveis() as $raiz) {
            $itens[] = [
                'nome' => $raiz,
                'caminho' => $raiz,
            ];
        }

        return [
            'atual' => '',
            'pai' => '',
            'itens' => $itens,
        ];
    }

    if (!caminhoPermitidoAplicacao($diretorio, 'dir') || !is_dir($diretorio) || !is_readable($diretorio)) {
        return null;
    }

    $itens = [];
    try {
        $iterador = new DirectoryIterator($diretorio);
    } catch (UnexpectedValueException $e) {
        return null;
    }

    foreach ($iterador as $item) {
        if (!$item->isDir() || $item->isDot()) {
            continue;
        }

        $caminho = $item->getPathname();
        if (!is_readable($caminho) || !caminhoPermitidoAplicacao($caminho, 'dir')) {
            continue;
        }

        $itens[] = [
            'nome' => $item->getFilename(),
            'caminho' => $caminho,
        ];
    }

    usort($itens, function ($a, $b) {
        return strnatcasecmp($a['nome'], $b['nome']);
    });

    return [
        'atual' => $diretorio,
        'pai' => obterDiretorioPaiNavegacao($diretorio),
        'itens' => $itens,
    ];
}

function iniciarEstadoAnaliseLote($dir, $threshold) {
    $arquivos = listarImagensRecursivamente($dir);

    return [
        'diretorio' => $dir,
        'threshold' => (int) $threshold,
        'arquivos' => $arquivos,
        'total' => count($arquivos),
        'fase' => 'hash',
        'offset_hash' => 0,
        'offset_comp' => 0,
        'hashes' => [],
        'grupos' => [],
        'usados' => [],
        'indice_bandas' => [],
        'quantidade_bandas' => calcularQuantidadeBandas($threshold, 64),
        'total_similares' => 0,
    ];
}

function processarProximoLoteAnalise(array &$estado) {
    $total = (int) ($estado['total'] ?? 0);
    $lote = TAMANHO_LOTE_ANALISE;

    if ($total === 0) {
        $estado['fase'] = 'finalizado';
        return [
            'ok' => true,
            'done' => true,
            'fase' => 'finalizado',
            'percentual' => 100,
            'mensagem' => 'Nenhuma imagem encontrada no diretorio informado.',
            'total' => 0,
            'grupos' => 0,
            'similares' => 0,
            'duplicatas' => [],
        ];
    }

    if (($estado['fase'] ?? 'hash') === 'hash') {
        $inicio = (int) ($estado['offset_hash'] ?? 0);
        $fim = min($inicio + $lote, $total);
        $cache = carregarCacheHashes();
        $hashesNovos = 0;
        $hashesCache = 0;

        for ($i = $inicio; $i < $fim; $i++) {
            $arquivo = $estado['arquivos'][$i];
            $chave = chaveCache($arquivo);

            if (isset($cache[$chave])) {
                $estado['hashes'][$arquivo] = $cache[$chave];
                $hashesCache++;
                continue;
            }

            $hash = gerarDHash($arquivo);
            if ($hash !== null) {
                $estado['hashes'][$arquivo] = $hash;
                $cache[$chave] = $hash;
                $hashesNovos++;
            }
        }

        if ($hashesNovos > 0) {
            salvarCacheHashes($cache);
        }

        $estado['offset_hash'] = $fim;
        $concluiuHash = $fim >= $total;

        if ($concluiuHash) {
            $estado['fase'] = 'comparacao';
            $indiceBandas = [];
            $quantidadeBandas = (int) ($estado['quantidade_bandas'] ?? 1);

            foreach ($estado['arquivos'] as $indiceArquivo => $arquivoLista) {
                if (!isset($estado['hashes'][$arquivoLista])) {
                    continue;
                }
                $bandas = dividirHashEmBandas($estado['hashes'][$arquivoLista], $quantidadeBandas);
                foreach ($bandas as $idxBanda => $valorBanda) {
                    $indiceBandas[$idxBanda][$valorBanda][] = $indiceArquivo;
                }
            }

            $estado['indice_bandas'] = $indiceBandas;
        }

        $percentual = (int) floor(($estado['offset_hash'] / $total) * 50);

        return [
            'ok' => true,
            'done' => false,
            'fase' => $estado['fase'],
            'percentual' => max(1, min(50, $percentual)),
            'mensagem' => 'Leitura de hashes em lotes de ' . $lote . ' imagens.',
            'detalhes' => 'Lote hash: ' . $inicio . '-' . max($inicio, $fim - 1) . ' de ' . ($total - 1)
                . ' | cache: ' . $hashesCache . ' | novos: ' . $hashesNovos,
            'processados' => $fim,
            'total' => $total,
            'grupos' => count($estado['grupos']),
            'similares' => (int) ($estado['total_similares'] ?? 0),
            'duplicatas' => [],
        ];
    }

    $inicioComp = (int) ($estado['offset_comp'] ?? 0);
    $fimComp = min($inicioComp + $lote, $total);
    $threshold = (int) ($estado['threshold'] ?? 5);
    $quantidadeBandas = (int) ($estado['quantidade_bandas'] ?? 1);
    $cacheMetricasOriginal = [];
    $duplicatasLote = [];

    for ($i = $inicioComp; $i < $fimComp; $i++) {
        if (isset($estado['usados'][$i])) {
            continue;
        }

        $img1 = $estado['arquivos'][$i];
        if (!isset($estado['hashes'][$img1])) {
            continue;
        }

        $hash1 = $estado['hashes'][$img1];
        $candidatos = [];
        $bandasImg1 = dividirHashEmBandas($hash1, $quantidadeBandas);

        foreach ($bandasImg1 as $idxBanda => $valorBanda) {
            if (!isset($estado['indice_bandas'][$idxBanda][$valorBanda])) {
                continue;
            }

            foreach ($estado['indice_bandas'][$idxBanda][$valorBanda] as $indiceCandidato) {
                if ($indiceCandidato <= $i || isset($estado['usados'][$indiceCandidato])) {
                    continue;
                }

                $candidatos[$indiceCandidato] = true;
            }
        }

        $grupo = [];
        foreach (array_keys($candidatos) as $indiceCandidato) {
            $img2 = $estado['arquivos'][$indiceCandidato];
            if (!isset($estado['hashes'][$img2])) {
                continue;
            }

            $dist = distanciaHamming($hash1, $estado['hashes'][$img2]);
            if ($dist <= $threshold) {
                $grupo[] = [
                    'arquivo' => $img2,
                    'distancia' => $dist,
                ];
                $estado['usados'][$indiceCandidato] = true;
                $estado['total_similares'] = (int) $estado['total_similares'] + 1;

                if (count($duplicatasLote) < 80) {
                    $duplicatasLote[] = [
                        'original' => $img1,
                        'similar' => $img2,
                        'distancia' => $dist,
                    ];
                }
            }
        }

        if (!empty($grupo)) {
            $participantes = [['arquivo' => $img1, 'distancia' => 0]];
            foreach ($grupo as $itemGrupo) {
                $participantes[] = $itemGrupo;
            }

            [$originalPreferencial, $grupoNormalizado] = selecionarOriginalPreferencial($participantes, $estado['hashes'], $cacheMetricasOriginal);
            if ($originalPreferencial !== null && !empty($grupoNormalizado)) {
                $estado['grupos'][$originalPreferencial] = $grupoNormalizado;
            }
            $estado['usados'][$i] = true;
        }
    }

    $estado['offset_comp'] = $fimComp;
    $finalizado = $fimComp >= $total;
    if ($finalizado) {
        $estado['fase'] = 'finalizado';
    }

    $percentual = 50 + (int) floor(($estado['offset_comp'] / $total) * 50);

    return [
        'ok' => true,
        'done' => $finalizado,
        'fase' => $estado['fase'],
        'percentual' => max(50, min(100, $percentual)),
        'mensagem' => $finalizado
            ? 'Comparacao finalizada. Preparando atualizacao dos resultados.'
            : 'Comparando em lotes de ' . $lote . ' imagens base.',
        'detalhes' => 'Lote comparacao: ' . $inicioComp . '-' . max($inicioComp, $fimComp - 1) . ' de ' . ($total - 1),
        'processados' => $fimComp,
        'total' => $total,
        'grupos' => count($estado['grupos']),
        'similares' => (int) ($estado['total_similares'] ?? 0),
        'duplicatas' => $duplicatasLote,
        'redirect' => $finalizado ? 'index.php' : null,
    ];
}

function iniciarEstadoCompactacaoLote($dir, $nivelCompactacao) {
    $arquivos = listarImagensRecursivamente($dir);

    return [
        'diretorio' => $dir,
        'nivel' => $nivelCompactacao,
        'arquivos' => $arquivos,
        'total' => count($arquivos),
        'offset' => 0,
        'compactadas' => 0,
        'sem_ganho' => 0,
        'falhas' => 0,
        'economia_total' => 0,
    ];
}

function processarProximoLoteCompactacao(array &$estado) {
    $total = (int) ($estado['total'] ?? 0);
    $lote = TAMANHO_LOTE_COMPACTACAO;
    $inicio = (int) ($estado['offset'] ?? 0);
    $tempoInicio = microtime(true);
    $tempoMaximoLote = 0.35;
    $minimoPorLote = 5;

    if ($total === 0) {
        return [
            'ok' => true,
            'done' => true,
            'percentual' => 100,
            'mensagem' => 'Nenhuma imagem encontrada para compactar.',
            'detalhes' => 'Verifique o diretorio informado.',
            'processados' => 0,
            'total' => 0,
            'compactadas' => 0,
            'sem_ganho' => 0,
            'falhas' => 0,
            'economia_total' => 0,
        ];
    }

    $fim = $inicio;
    $ultimoArquivo = '';

    for ($i = $inicio; $i < $total; $i++) {
        $arquivo = $estado['arquivos'][$i];
        $ultimoArquivo = $arquivo;
        $resultadoCompactacao = compactarImagem($arquivo, $estado['nivel'] ?? 'medio');

        if (($resultadoCompactacao['status'] ?? '') === 'compactada') {
            $estado['compactadas'] = (int) $estado['compactadas'] + 1;
            $estado['economia_total'] = (int) $estado['economia_total'] + (int) ($resultadoCompactacao['economia_bytes'] ?? 0);
        } elseif (($resultadoCompactacao['status'] ?? '') === 'sem_ganho') {
            $estado['sem_ganho'] = (int) $estado['sem_ganho'] + 1;
        } else {
            $estado['falhas'] = (int) $estado['falhas'] + 1;
        }

        $fim = $i + 1;
        $processadosNoLote = $fim - $inicio;
        $tempoDecorrido = microtime(true) - $tempoInicio;

        if ($processadosNoLote >= $lote) {
            break;
        }

        if ($processadosNoLote >= $minimoPorLote && $tempoDecorrido >= $tempoMaximoLote) {
            break;
        }
    }

    $estado['offset'] = $fim;
    $finalizado = $fim >= $total;
    $percentual = (int) floor(($fim / $total) * 100);

    return [
        'ok' => true,
        'done' => $finalizado,
        'percentual' => max(1, min(100, $percentual)),
        'mensagem' => $finalizado
            ? 'Compactacao concluida. Preparando atualizacao da tela...'
            : 'Compactando imagens em lotes de ' . $lote . ' arquivos.',
        'detalhes' => 'Lote: ' . $inicio . '-' . max($inicio, $fim - 1) . ' de ' . ($total - 1)
            . ($ultimoArquivo !== '' ? ' | arquivo: ' . basename($ultimoArquivo) : ''),
        'processados' => $fim,
        'total' => $total,
        'compactadas' => (int) ($estado['compactadas'] ?? 0),
        'sem_ganho' => (int) ($estado['sem_ganho'] ?? 0),
        'falhas' => (int) ($estado['falhas'] ?? 0),
        'economia_total' => (int) ($estado['economia_total'] ?? 0),
        'economia_total_formatada' => formatarBytes((int) ($estado['economia_total'] ?? 0)),
        'redirect' => $finalizado ? 'index.php' : null,
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfRecebido = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $csrfRecebido)) {
        definirFlash('Sessao expirada. Atualize a pagina e tente novamente.', 'danger', $abaAtiva);
        header('Location: index.php');
        exit;
    }

    $acao = $_POST['acao'] ?? '';

    if ($acao === 'login') {
        $usuarioLogin = trim((string) ($_POST['usuario'] ?? ''));
        $senhaLogin = (string) ($_POST['senha'] ?? '');

        if (autenticacaoAplicacaoValida($usuarioLogin, $senhaLogin)) {
            registrarAutenticacaoAplicacao($usuarioLogin);
            definirFlash('Acesso autorizado com sucesso.', 'success', 'comparar');
        } else {
            definirFlash('Usuario ou senha invalidos.', 'danger', 'comparar');
        }

        header('Location: index.php');
        exit;
    }

    if ($acao === 'logout') {
        encerrarAutenticacaoAplicacao();
        definirFlash('Sessao encerrada.', 'info', 'comparar');
        header('Location: index.php');
        exit;
    }

    if ($autenticacaoObrigatoria && !aplicacaoAutenticada()) {
        http_response_code(403);
        definirFlash('Autenticacao obrigatoria para continuar.', 'danger', 'comparar');
        header('Location: index.php');
        exit;
    }

    if ($acao === 'listar_diretorios') {
        $diretorioNavegacao = normalizarDiretorioNavegacao($_POST['diretorio_navegacao'] ?? '');
        $dadosDiretorios = listarDiretoriosNavegacao($diretorioNavegacao);

        if ($dadosDiretorios === null) {
            responderJsonAnalise([
                'ok' => false,
                'mensagem' => 'Diretorio invalido ou sem permissao de leitura.',
            ]);
        }

        responderJsonAnalise([
            'ok' => true,
            'atual' => $dadosDiretorios['atual'],
            'pai' => $dadosDiretorios['pai'],
            'itens' => $dadosDiretorios['itens'],
        ]);
    }

    if ($acao === 'analisar_lote_iniciar' || $acao === 'analisar_lote_proximo') {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);

        if ($acao === 'analisar_lote_iniciar') {
            $dir = trim($_POST['diretorio'] ?? '');
            $threshold = (int) ($_POST['threshold'] ?? 5);
            $threshold = max(0, min(10, $threshold));

            if ($dir === '' || !is_dir($dir) || !caminhoPermitidoAplicacao($dir, 'dir')) {
                responderJsonAnalise([
                    'ok' => false,
                    'done' => true,
                    'mensagem' => 'Diretorio invalido ou fora das pastas permitidas para analise.',
                ]);
            }

            $diretorioAtual = $dir;
            $thresholdAtual = $threshold;
            $_SESSION['aba_ativa'] = 'comparar';
            $_SESSION['preview_lote_permitidos'] = [];
            $_SESSION['analise_lote'] = iniciarEstadoAnaliseLote($dir, $threshold);
        }

        if (empty($_SESSION['analise_lote']) || !is_array($_SESSION['analise_lote'])) {
            responderJsonAnalise([
                'ok' => false,
                'done' => true,
                'mensagem' => 'Nao existe analise em andamento. Inicie novamente.',
            ]);
        }

        $estado = $_SESSION['analise_lote'];
        $resultadoLote = processarProximoLoteAnalise($estado);
        $_SESSION['analise_lote'] = $estado;

        if (!empty($resultadoLote['duplicatas']) && is_array($resultadoLote['duplicatas'])) {
            if (empty($_SESSION['preview_lote_permitidos']) || !is_array($_SESSION['preview_lote_permitidos'])) {
                $_SESSION['preview_lote_permitidos'] = [];
            }

            foreach ($resultadoLote['duplicatas'] as $dup) {
                if (isset($dup['original']) && is_string($dup['original'])) {
                    $_SESSION['preview_lote_permitidos'][$dup['original']] = true;
                }
                if (isset($dup['similar']) && is_string($dup['similar'])) {
                    $_SESSION['preview_lote_permitidos'][$dup['similar']] = true;
                }
            }
        }

        if (!empty($resultadoLote['done'])) {
            $_SESSION['grupos'] = $estado['grupos'] ?? [];
            $_SESSION['diretorio_analisado'] = $estado['diretorio'] ?? '';
            $_SESSION['threshold_analisado'] = (int) ($estado['threshold'] ?? 5);
            $_SESSION['aba_ativa'] = 'comparar';
            definirFlash('Analise concluida em lotes de ' . TAMANHO_LOTE_ANALISE
                . '. Grupos: ' . count($_SESSION['grupos'])
                . '. Similares: ' . (int) ($estado['total_similares'] ?? 0) . '.', 'info', 'comparar');
            unset($_SESSION['analise_lote']);
            unset($_SESSION['preview_lote_permitidos']);
        }

        responderJsonAnalise($resultadoLote);
    }

    if ($acao === 'compactar_lote_iniciar' || $acao === 'compactar_lote_proximo') {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $abaAtiva = 'compactar';
        $_SESSION['aba_ativa'] = $abaAtiva;

        if ($acao === 'compactar_lote_iniciar') {
            $dir = trim($_POST['diretorio'] ?? '');
            $nivelCompactacao = (string) ($_POST['nivel_compactacao'] ?? 'medio');
            if (!in_array($nivelCompactacao, $niveisCompactacaoPermitidos, true)) {
                $nivelCompactacao = 'medio';
            }

            if ($dir === '' || !is_dir($dir) || !caminhoPermitidoAplicacao($dir, 'dir')) {
                responderJsonAnalise([
                    'ok' => false,
                    'done' => true,
                    'mensagem' => 'Diretorio invalido ou fora das pastas permitidas para compactacao.',
                ]);
            }

            $_SESSION['compactacao_lote'] = iniciarEstadoCompactacaoLote($dir, $nivelCompactacao);
            $_SESSION['diretorio_analisado'] = $dir;
            $_SESSION['compactacao_nivel'] = $nivelCompactacao;
        }

        if (empty($_SESSION['compactacao_lote']) || !is_array($_SESSION['compactacao_lote'])) {
            responderJsonAnalise([
                'ok' => false,
                'done' => true,
                'mensagem' => 'Nao existe compactacao em andamento. Inicie novamente.',
            ]);
        }

        $estadoCompactacao = $_SESSION['compactacao_lote'];
        $resultadoCompactacaoLote = processarProximoLoteCompactacao($estadoCompactacao);
        $_SESSION['compactacao_lote'] = $estadoCompactacao;

        if (!empty($resultadoCompactacaoLote['done'])) {
            $_SESSION['diretorio_analisado'] = $estadoCompactacao['diretorio'] ?? '';
            $_SESSION['compactacao_nivel'] = $estadoCompactacao['nivel'] ?? 'medio';
            definirFlash('Compactacao concluida. Compactadas: ' . (int) ($estadoCompactacao['compactadas'] ?? 0)
                . '. Geradas sem ganho: ' . (int) ($estadoCompactacao['sem_ganho'] ?? 0)
                . '. Falhas: ' . (int) ($estadoCompactacao['falhas'] ?? 0)
                . '. Economia total: ' . formatarBytes((int) ($estadoCompactacao['economia_total'] ?? 0))
                . '. Nivel: ' . ucfirst((string) ($estadoCompactacao['nivel'] ?? 'medio'))
                . '. Arquivos _compress sao salvos na mesma pasta da imagem original.', 'success', 'compactar');
            unset($_SESSION['compactacao_lote']);
        }

        responderJsonAnalise($resultadoCompactacaoLote);
    }

    if ($acao === 'compactar') {
        $dir = trim($_POST['diretorio'] ?? '');
        $nivelCompactacao = (string) ($_POST['nivel_compactacao'] ?? 'medio');
        if (!in_array($nivelCompactacao, $niveisCompactacaoPermitidos, true)) {
            $nivelCompactacao = 'medio';
        }

        $diretorioAtual = $dir;
        $abaAtiva = 'compactar';
        $nivelCompactacaoAtual = $nivelCompactacao;

        if ($dir === '' || !is_dir($dir) || !caminhoPermitidoAplicacao($dir, 'dir')) {
            definirFlash('Diretorio invalido ou fora das pastas permitidas para compactacao.', 'danger', 'compactar');
            $_SESSION['diretorio_analisado'] = $diretorioAtual;
            $_SESSION['aba_ativa'] = $abaAtiva;
            $_SESSION['compactacao_nivel'] = $nivelCompactacaoAtual;
            header('Location: index.php');
            exit;
        }

        $arquivos = listarImagensRecursivamente($dir);
        if (empty($arquivos)) {
            definirFlash('Nenhuma imagem encontrada para compactar.', 'danger', 'compactar');
            $_SESSION['diretorio_analisado'] = $diretorioAtual;
            $_SESSION['aba_ativa'] = $abaAtiva;
            $_SESSION['compactacao_nivel'] = $nivelCompactacaoAtual;
            header('Location: index.php');
            exit;
        }

        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        $compactadas = 0;
        $semGanho = 0;
        $falhas = 0;
        $economiaTotal = 0;

        foreach ($arquivos as $arquivo) {
            $resultadoCompactacao = compactarImagem($arquivo, $nivelCompactacaoAtual);

            if ($resultadoCompactacao['status'] === 'compactada') {
                $compactadas++;
                $economiaTotal += (int) $resultadoCompactacao['economia_bytes'];
            } elseif ($resultadoCompactacao['status'] === 'sem_ganho') {
                $semGanho++;
            } else {
                $falhas++;
            }
        }

        $_SESSION['diretorio_analisado'] = $diretorioAtual;
        $_SESSION['aba_ativa'] = $abaAtiva;
        $_SESSION['compactacao_nivel'] = $nivelCompactacaoAtual;
        definirFlash('Compactacao concluida. Compactadas: ' . $compactadas
            . '. Geradas sem ganho: ' . $semGanho
            . '. Falhas: ' . $falhas
            . '. Economia total: ' . formatarBytes($economiaTotal)
            . '. Nivel: ' . ucfirst($nivelCompactacaoAtual)
            . '. Arquivos _compress sao salvos na mesma pasta da imagem original.', 'success', 'compactar');
        header('Location: index.php');
        exit;
    }

    if ($acao === 'analisar_stream') {
        ignore_user_abort(true);

        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE);

        $dir = trim($_POST['diretorio'] ?? '');
        $threshold = (int) ($_POST['threshold'] ?? 5);
        $threshold = max(0, min(10, $threshold));

        $diretorioAtual = $dir;
        $thresholdAtual = $threshold;

        // Fechar sessao antes de iniciar stream para nao manter lock
        session_write_close();

        // Limpar qualquer buffer ativo para nao bloquear o flush
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }

        header('Content-Type: application/x-ndjson; charset=UTF-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
        header('Pragma: no-cache');
        header('X-Accel-Buffering: no');
        header('Connection: keep-alive');

        $emitir = static function (array $payload) {
            $linha = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($linha !== false) {
                echo $linha . "\n";
                @flush();
            }
        };

        // Padding inicial para forcar envio dos headers ao cliente
        echo str_repeat(' ', 4096) . "\n";
        @flush();

        $emitir([
            'type' => 'status',
            'mensagem' => 'Conexao de acompanhamento iniciada.',
        ]);

        if ($dir === '' || !is_dir($dir) || !caminhoPermitidoAplicacao($dir, 'dir')) {
            $emitir([
                'type' => 'error',
                'mensagem' => 'Diretorio invalido ou fora das pastas permitidas para analise.',
            ]);
            exit;
        }

        $resultadoAnalise = executarAnaliseDiretorio($dir, $threshold, $emitir);

        // Reabrir sessao para gravar resultados apos stream concluir
        @session_start();
        $_SESSION['grupos'] = $resultadoAnalise['grupos'];
        $_SESSION['diretorio_analisado'] = $diretorioAtual;
        $_SESSION['threshold_analisado'] = $thresholdAtual;
        $_SESSION['aba_ativa'] = 'comparar';
        definirFlash('Analise concluida. Grupos: ' . count($resultadoAnalise['grupos'])
            . '. Similares: ' . (int) $resultadoAnalise['total_similares'] . '.', 'info', 'comparar');
        session_write_close();

        $emitir([
            'type' => 'done',
            'grupos' => count($resultadoAnalise['grupos']),
            'similares' => (int) $resultadoAnalise['total_similares'],
            'redirect' => 'index.php',
        ]);
        exit;
    }

    if ($acao === 'analisar') {
        if (function_exists('set_time_limit')) {
            set_time_limit(0);
        }

        ini_set('memory_limit', '512M');

        $dir = trim($_POST['diretorio'] ?? '');
        $threshold = (int) ($_POST['threshold'] ?? 5);
        $threshold = max(0, min(10, $threshold));

        $diretorioAtual = $dir;
        $thresholdAtual = $threshold;

        if ($dir === '' || !is_dir($dir) || !caminhoPermitidoAplicacao($dir, 'dir')) {
            $_SESSION['grupos'] = [];
            definirFlash('Diretorio invalido ou fora das pastas permitidas para analise.', 'danger', 'comparar');
            $_SESSION['diretorio_analisado'] = $diretorioAtual;
            $_SESSION['threshold_analisado'] = $thresholdAtual;
            header('Location: index.php');
            exit;
        }

        $resultadoAnalise = executarAnaliseDiretorio($dir, $threshold);
        $grupos = $resultadoAnalise['grupos'];

        $_SESSION['grupos'] = $grupos;
        $_SESSION['diretorio_analisado'] = $diretorioAtual;
        $_SESSION['threshold_analisado'] = $thresholdAtual;
        $_SESSION['aba_ativa'] = 'comparar';
        definirFlash('Analise concluida. Grupos: ' . count($grupos)
            . '. Similares: ' . (int) $resultadoAnalise['total_similares'] . '.', 'info', 'comparar');
        header('Location: index.php');
        exit;
    }

    if ($acao === 'excluir') {
        $selecionados = $_POST['excluir'] ?? [];
        if (!is_array($selecionados)) {
            $selecionados = [];
        }

        $filtroDistanciaAtual = (int) ($_POST['filtro_distancia'] ?? $filtroDistanciaAtual);
        $filtroDistanciaAtual = max(0, min(64, $filtroDistanciaAtual));

        $ordenacaoAtual = (string) ($_POST['ordenacao_cards'] ?? $ordenacaoAtual);
        if (!in_array($ordenacaoAtual, $ordenacoesPermitidas, true)) {
            $ordenacaoAtual = 'padrao';
        }

        $permitidos = [];
        foreach ($grupos as $original => $similares) {
            foreach ($similares as $s) {
                if (isset($s['arquivo'])) {
                    $permitidos[$s['arquivo']] = true;
                }
            }
        }

        $apagadas = 0;
        $falhas = 0;

        foreach ($selecionados as $arquivo) {
            if (!is_string($arquivo) || !isset($permitidos[$arquivo]) || !caminhoPermitidoAplicacao($arquivo, 'file')) {
                continue;
            }

            if (file_exists($arquivo) && is_file($arquivo) && is_writable($arquivo)) {
                if (unlink($arquivo)) {
                    $apagadas++;
                } else {
                    $falhas++;
                }
            } else {
                $falhas++;
            }
        }

        $gruposAtualizados = [];
        foreach ($grupos as $original => $similares) {
            if (!file_exists($original)) {
                continue;
            }

            $similaresFiltrados = [];
            foreach ($similares as $s) {
                if (isset($s['arquivo']) && file_exists($s['arquivo'])) {
                    $similaresFiltrados[] = $s;
                }
            }

            if (!empty($similaresFiltrados)) {
                $gruposAtualizados[$original] = $similaresFiltrados;
            }
        }

        $_SESSION['grupos'] = $gruposAtualizados;
        $_SESSION['filtro_distancia'] = $filtroDistanciaAtual;
        $_SESSION['ordenacao_cards'] = $ordenacaoAtual;
        $_SESSION['aba_ativa'] = 'comparar';
        definirFlash("Exclusao concluida. Apagadas: {$apagadas}. Falhas: {$falhas}.", 'info', 'comparar');
        header('Location: index.php');
        exit;
    }
}

$grupos = $_SESSION['grupos'] ?? [];
$flash = $_SESSION['flash'] ?? null;
${'flashTipo'} = $_SESSION['flash_tipo'] ?? 'info';
${'flashAba'} = $_SESSION['flash_aba'] ?? $abaAtiva;
unset($_SESSION['flash']);
unset($_SESSION['flash_tipo']);
unset($_SESSION['flash_aba']);

$totalGrupos = count($grupos);
$totalSimilares = 0;
foreach ($grupos as $similares) {
    $totalSimilares += count($similares);
}

if ($autenticacaoObrigatoria && !aplicacaoAutenticada()) {
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Acesso Protegido</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { font-family: 'Manrope', sans-serif; min-height: 100vh; background: linear-gradient(160deg, #f7f1e6, #dcecf8); color: #1d2939; }
        .login-card { max-width: 460px; border: 0; border-radius: 18px; box-shadow: 0 18px 48px rgba(8, 26, 46, 0.14); }
    </style>
</head>
<body class="d-flex align-items-center justify-content-center p-4">
    <main class="card login-card w-100">
        <div class="card-body p-4 p-md-5">
            <h1 class="h4 mb-2">Acesso protegido</h1>
            <p class="text-secondary mb-4">Este ambiente exige autenticacao antes de analisar, excluir ou compactar arquivos do servidor.</p>
            <?php if ($flash): ?>
                <div class="alert alert-<?= htmlspecialchars($flashTipo, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <form method="POST">
                <input type="hidden" name="acao" value="login">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="usuarioLogin">Usuario</label>
                    <input type="text" class="form-control" id="usuarioLogin" name="usuario" value="<?= htmlspecialchars($usuarioConfigurado, ENT_QUOTES, 'UTF-8') ?>" autocomplete="username" required>
                </div>
                <div class="mb-4">
                    <label class="form-label fw-semibold" for="senhaLogin">Senha</label>
                    <input type="password" class="form-control" id="senhaLogin" name="senha" autocomplete="current-password" required>
                </div>
                <button type="submit" class="btn btn-primary w-100">Entrar</button>
            </form>
        </div>
    </main>
</body>
</html>
<?php
    exit;
}
?>
<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Detector de Imagens Duplicadas</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">

    <style>
        :root {
            --bg-start: #fdf7ee;
            --bg-end: #dcecf8;
            --card: #ffffff;
            --ink: #1d2939;
            --accent: #0f9d7a;
            --accent-2: #075985;
            --soft: #eef6ff;
            --danger: #b42318;
        }

        body {
            font-family: 'Manrope', sans-serif;
            background: radial-gradient(circle at 8% 10%, #fff3da 0%, transparent 36%), radial-gradient(circle at 90% 18%, #d9f2ff 0%, transparent 30%), linear-gradient(160deg, var(--bg-start), var(--bg-end));
            color: var(--ink);
            min-height: 100vh;
        }

        .hero {
            border: 0;
            border-radius: 18px;
            background: linear-gradient(135deg, #0f172a, #0b6e84);
            color: #f8fafc;
            box-shadow: 0 14px 30px rgba(3, 12, 27, 0.25);
        }

        .hero h1 {
            font-weight: 800;
            letter-spacing: 0.2px;
        }

        .panel {
            border: 0;
            border-radius: 14px;
            background: var(--card);
            box-shadow: 0 10px 24px rgba(10, 23, 44, 0.08);
        }

        .menu-operacoes {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            margin-bottom: 18px;
        }

        .menu-operacoes-item {
            border: 1px solid rgba(11, 110, 132, 0.18);
            background: rgba(255, 255, 255, 0.85);
            color: #0f172a;
            border-radius: 999px;
            padding: 10px 16px;
            font-weight: 800;
            letter-spacing: 0.2px;
            transition: transform 0.18s ease, box-shadow 0.18s ease, background 0.18s ease;
        }

        .menu-operacoes-item:hover {
            transform: translateY(-1px);
            box-shadow: 0 10px 20px rgba(7, 89, 133, 0.12);
        }

        .menu-operacoes-item.ativo {
            background: linear-gradient(90deg, var(--accent), var(--accent-2));
            border-color: transparent;
            color: #fff;
            box-shadow: 0 10px 20px rgba(7, 89, 133, 0.18);
        }

        .painel-operacao {
            display: none;
        }

        .painel-operacao.ativo {
            display: block;
        }

        .painel-placeholder {
            padding: 28px;
        }

        .painel-placeholder h2 {
            font-weight: 800;
            margin-bottom: 8px;
        }

        .painel-placeholder p {
            margin-bottom: 0;
            color: #475467;
        }

        .seletor-pasta-overlay {
            position: fixed;
            inset: 0;
            background: rgba(7, 18, 34, 0.58);
            backdrop-filter: blur(6px);
            display: none;
            z-index: 10010;
            padding: 24px;
        }

        .seletor-pasta-overlay.ativo {
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .seletor-pasta-modal {
            width: min(920px, 96vw);
            max-height: 88vh;
            display: flex;
            flex-direction: column;
            border-radius: 18px;
            overflow: hidden;
            background: linear-gradient(180deg, #fbfdff 0%, #f2f8fc 100%);
            box-shadow: 0 24px 80px rgba(6, 19, 38, 0.28);
            border: 1px solid rgba(207, 226, 238, 0.85);
        }

        .seletor-pasta-topo {
            padding: 18px 20px 14px;
            background: linear-gradient(135deg, #0f172a, #0b6e84);
            color: #f8fafc;
        }

        .seletor-pasta-topo h3 {
            margin: 0;
            font-size: 18px;
            font-weight: 800;
        }

        .seletor-pasta-topo p {
            margin: 4px 0 0;
            font-size: 13px;
            color: rgba(248, 250, 252, 0.82);
        }

        .seletor-pasta-barra {
            display: grid;
            grid-template-columns: auto 1fr auto;
            gap: 12px;
            align-items: center;
            padding: 14px 20px;
            border-bottom: 1px solid #d9e7f0;
            background: rgba(255, 255, 255, 0.88);
        }

        .seletor-pasta-caminho {
            min-height: 44px;
            display: flex;
            align-items: center;
            padding: 10px 12px;
            border-radius: 12px;
            background: #eef6fb;
            border: 1px solid #d6e7f2;
            font-size: 13px;
            color: #334155;
            word-break: break-all;
        }

        .seletor-pasta-corpo {
            padding: 18px 20px;
            overflow: auto;
        }

        .seletor-pasta-lista {
            display: grid;
            gap: 10px;
        }

        .seletor-pasta-item {
            display: grid;
            grid-template-columns: 1fr auto;
            gap: 14px;
            align-items: center;
            border: 1px solid #d7e6f2;
            background: rgba(255, 255, 255, 0.96);
            border-radius: 14px;
            padding: 14px 16px;
        }

        .seletor-pasta-item:hover {
            border-color: #aacde1;
            box-shadow: 0 10px 24px rgba(13, 42, 71, 0.08);
        }

        .seletor-pasta-item-titulo {
            display: flex;
            align-items: center;
            gap: 10px;
            font-weight: 800;
            color: #0f172a;
        }

        .seletor-pasta-icone {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: #dff4ec;
            color: #0c7a5d;
            font-size: 18px;
            flex-shrink: 0;
        }

        .seletor-pasta-acoes {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
            justify-content: flex-end;
        }

        .seletor-pasta-vazio {
            color: #475467;
            font-size: 14px;
            padding: 18px;
            text-align: center;
            border: 1px dashed #c8dae6;
            border-radius: 14px;
            background: rgba(255, 255, 255, 0.7);
        }

        .seletor-pasta-rodape {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            padding: 14px 20px 18px;
            border-top: 1px solid #d9e7f0;
            background: rgba(255, 255, 255, 0.92);
        }

        @media (max-width: 767px) {
            .seletor-pasta-barra,
            .seletor-pasta-item,
            .seletor-pasta-rodape {
                grid-template-columns: 1fr;
                flex-direction: column;
                align-items: stretch;
            }

            .seletor-pasta-acoes {
                justify-content: stretch;
            }

            .seletor-pasta-acoes .btn {
                width: 100%;
            }
        }

        .stats-pill {
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.17);
            padding: 6px 12px;
            font-size: 12px;
            font-weight: 700;
        }

        .imagem-padrao {
            width: 100%;
            height: 150px;
            object-fit: cover;
            border-radius: 10px;
            cursor: zoom-in;
        }

        .painel-duplicidades-tempo-real {
            display: none;
            margin-top: 12px;
            border: 1px solid #d1e4f5;
            border-radius: 10px;
            background: #f7fbff;
            max-height: 260px;
            overflow: auto;
        }

        .painel-duplicidades-tempo-real ul {
            margin: 0;
            padding: 10px 14px;
            list-style: none;
            font-size: 13px;
        }

        .painel-duplicidades-tempo-real li {
            padding: 8px 0;
            border-bottom: 1px dashed #cfe1f0;
        }

        .painel-duplicidades-tempo-real li:last-child {
            border-bottom: 0;
        }

        .preview-duplicidade-item {
            display: grid;
            grid-template-columns: 72px 72px 1fr;
            gap: 10px;
            align-items: center;
        }

        .preview-duplicidade-thumb {
            width: 72px;
            height: 72px;
            object-fit: cover;
            border-radius: 8px;
            border: 1px solid #c9ddef;
            background: #e8f3ff;
            cursor: zoom-in;
        }

        .preview-duplicidade-meta {
            display: flex;
            flex-direction: column;
            gap: 2px;
            min-width: 0;
        }

        .preview-duplicidade-meta strong,
        .preview-duplicidade-meta small {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .detalhes-progresso {
            margin-top: 8px;
            font-size: 12px;
            color: #334155;
        }

        .lightbox-overlay {
            position: fixed;
            inset: 0;
            background: rgba(4, 15, 29, 0.86);
            display: none;
            z-index: 9999;
            padding: 20px;
        }

        .lightbox-overlay.ativo {
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .lightbox-conteudo {
            width: min(96vw, 1120px);
            max-height: 92vh;
            background: #08101f;
            border-radius: 12px;
            padding: 12px;
            box-shadow: 0 12px 34px rgba(0, 0, 0, 0.45);
        }

        .lightbox-topo {
            display: flex;
            justify-content: flex-end;
            margin-bottom: 8px;
        }

        .lightbox-topo button {
            border: 0;
            border-radius: 8px;
            padding: 6px 10px;
            background: #d6e7ff;
            color: #0a213f;
            font-weight: 700;
        }

        .lightbox-imagem {
            width: 100%;
            max-height: calc(92vh - 100px);
            object-fit: contain;
            border-radius: 8px;
            background: #02070f;
        }

        .lightbox-legenda {
            color: #d6e5fa;
            margin-top: 8px;
            font-size: 13px;
            word-break: break-all;
        }

        .card-meta {
            font-size: 12px;
            line-height: 1.35;
        }

        .card-caminho {
            word-break: break-all;
        }

        .card-destaque {
            border: 2px solid var(--accent);
        }

        .grupo-card {
            border: 0;
            border-radius: 12px;
            box-shadow: 0 8px 18px rgba(15, 23, 42, 0.08);
        }

        .grupo-header {
            background: linear-gradient(90deg, #0f172a, #0b6e84);
            color: #fff;
            border-top-left-radius: 12px;
            border-top-right-radius: 12px;
        }

        .btn-analise {
            background: linear-gradient(90deg, var(--accent), var(--accent-2));
            border: 0;
            font-weight: 700;
        }

        .btn-analise:hover {
            filter: brightness(0.95);
        }

        .progress-analise {
            display: none;
        }

        .fade-in {
            animation: fadeInUp 0.5s ease;
        }

        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(10px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body>
<main class="container py-4 py-md-5">
    <header class="hero p-4 p-md-5 mb-4 fade-in">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-3">
            <div>
                <h1 class="h3 mb-2">Detector de Imagens Semelhantes</h1>
                <p class="mb-0">Analise, compare e exclua imagens sem sair da mesma tela.</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if ($autenticacaoObrigatoria && $usuarioAtual !== ''): ?>
                    <form method="POST" class="d-inline-flex">
                        <input type="hidden" name="acao" value="logout">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="btn btn-outline-light btn-sm">Sair (<?= htmlspecialchars($usuarioAtual, ENT_QUOTES, 'UTF-8') ?>)</button>
                    </form>
                <?php endif; ?>
                <span class="stats-pill">Grupos: <?= (int) $totalGrupos ?></span>
                <span class="stats-pill">Similares: <?= (int) $totalSimilares ?></span>
            </div>
        </div>
    </header>

    <?php if ($flash): ?>
        <div class="alert alert-<?= htmlspecialchars($flashTipo, ENT_QUOTES, 'UTF-8') ?> panel fade-in <?= $flashAba !== $abaAtiva ? 'd-none' : '' ?>" id="flashMensagem" data-flash-aba="<?= htmlspecialchars($flashAba, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <nav class="menu-operacoes fade-in" aria-label="Operacoes principais" data-aba-inicial="<?= htmlspecialchars($abaAtiva, ENT_QUOTES, 'UTF-8') ?>">
        <button type="button" class="menu-operacoes-item <?= $abaAtiva === 'comparar' ? 'ativo' : '' ?>" data-operacao="comparar">Comparar</button>
        <button type="button" class="menu-operacoes-item <?= $abaAtiva === 'compactar' ? 'ativo' : '' ?>" data-operacao="compactar">Compactar</button>
        <button type="button" class="menu-operacoes-item <?= $abaAtiva === 'config' ? 'ativo' : '' ?>" data-operacao="config">Config</button>
        <button type="button" class="menu-operacoes-item <?= $abaAtiva === 'renomear' ? 'ativo' : '' ?>" data-operacao="renomear">Renomear</button>
    </nav>

    <section class="painel-operacao <?= $abaAtiva === 'comparar' ? 'ativo' : '' ?>" id="painelOperacaoComparar" data-operacao="comparar">
    <section class="panel p-4 mb-4 fade-in" aria-labelledby="titulo-analise">
        <h2 id="titulo-analise" class="h5 mb-3">Painel de analise</h2>
        <form method="POST" class="row g-3 align-items-end" id="formAnalise" onsubmit="return iniciarAnaliseVisual(event);">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="col-12 col-lg-8">
                <label class="form-label fw-semibold" for="diretorio">Diretorio das imagens</label>
                <div class="input-group">
                    <input type="text" id="diretorio" name="diretorio" class="form-control" required placeholder="C:/imagens" value="<?= htmlspecialchars($diretorioAtual, ENT_QUOTES, 'UTF-8') ?>">
                    <button type="button" class="btn btn-outline-secondary btn-selecionar-pasta" data-input-destino="diretorio">Selecionar pasta</button>
                </div>
            </div>

            <div class="col-6 col-lg-2">
                <label class="form-label fw-semibold" for="threshold">Sensibilidade</label>
                <input type="number" id="threshold" name="threshold" class="form-control" min="0" max="10" value="<?= (int) $thresholdAtual ?>">
            </div>

            <div class="col-6 col-lg-2 d-grid">
                <button class="btn btn-primary btn-analise" type="submit" id="btnAnalisar" name="acao" value="analisar">Analisar</button>
            </div>

            <div class="col-12 progress-analise" id="progressAnaliseWrap">
                <div class="d-flex justify-content-between mb-1">
                    <small class="fw-semibold">Processando comparacao...</small>
                    <small id="progressAnaliseTexto">0%</small>
                </div>
                <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="progressAnaliseBarraWrap">
                    <div class="progress-bar progress-bar-striped progress-bar-animated" id="progressAnaliseBarra" style="width: 0%"></div>
                </div>
                <div class="small mt-2" id="statusAnaliseTexto">Preparando...</div>
                <div class="detalhes-progresso" id="detalhesProgressoTexto">Aguardando inicio.</div>
            </div>

            <div class="col-12 painel-duplicidades-tempo-real" id="painelDuplicidadesTempoReal" aria-live="polite">
                <ul id="listaDuplicidadesTempoReal"></ul>
            </div>
        </form>
    </section>

    <?php if (empty($grupos)): ?>
        <section class="panel p-4 text-center fade-in" aria-live="polite">
            <p class="mb-0">Nenhum grupo de imagens semelhantes para exibir no momento.</p>
        </section>
    <?php else: ?>
        <section class="fade-in" aria-labelledby="titulo-resultados">
            <h2 id="titulo-resultados" class="h5 mb-3">Painel de resultados</h2>
            <form method="POST" onsubmit="return confirm('Deseja realmente excluir as imagens selecionadas?');">
            <input type="hidden" name="acao" value="excluir">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">

            <div class="panel p-3 mb-3 d-flex flex-wrap justify-content-between gap-2 align-items-center">
                <div class="d-flex flex-wrap gap-2 align-items-center">
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="marcarTodos(true)">Selecionar todas</button>
                    <button type="button" class="btn btn-outline-secondary btn-sm" onclick="marcarTodos(false)">Limpar selecao</button>

                    <div class="d-flex align-items-center gap-1 ms-0 ms-md-2">
                        <label for="filtroDistancia" class="small fw-semibold mb-0">Distancia max.</label>
                        <input type="number" class="form-control form-control-sm" id="filtroDistancia" min="0" max="64" value="<?= (int) $filtroDistanciaAtual ?>" style="width: 86px;">
                    </div>

                    <div class="d-flex align-items-center gap-1">
                        <label for="ordenacaoCards" class="small fw-semibold mb-0">Ordenar</label>
                        <select class="form-select form-select-sm" id="ordenacaoCards" style="width: 180px;">
                            <option value="padrao">Padrao</option>
                            <option value="distancia_asc">Menor distancia</option>
                            <option value="tamanho_desc">Maior tamanho</option>
                            <option value="tamanho_asc">Menor tamanho</option>
                            <option value="data_desc">Mais recente</option>
                            <option value="data_asc">Mais antiga</option>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn btn-danger">Excluir selecionadas</button>
            </div>

            <input type="hidden" name="filtro_distancia" id="filtroDistanciaHidden" value="<?= (int) $filtroDistanciaAtual ?>">
            <input type="hidden" name="ordenacao_cards" id="ordenacaoCardsHidden" value="<?= htmlspecialchars($ordenacaoAtual, ENT_QUOTES, 'UTF-8') ?>">

            <?php foreach ($grupos as $original => $similares): ?>
                <?php $infoOriginal = obterInfoImagem($original); ?>
                <?php
                $maxBytes = 0;
                $maxTs = 0;
                $mapInfoSimilares = [];

                foreach ($similares as $s) {
                    if (!isset($s['arquivo'])) {
                        continue;
                    }

                    $caminhoSimilar = $s['arquivo'];
                    $mapInfoSimilares[$caminhoSimilar] = obterInfoImagem($caminhoSimilar);

                    $maxBytes = max($maxBytes, $mapInfoSimilares[$caminhoSimilar]['tamanho_bytes']);
                    $maxTs = max($maxTs, $mapInfoSimilares[$caminhoSimilar]['modificado_ts']);
                }
                ?>

                <div class="grupo-card card mb-4">
                    <div class="grupo-header card-header d-flex justify-content-between align-items-center">
                        <span>Grupo de imagens semelhantes</span>
                        <small class="contador-visiveis"><?= (int) count($similares) ?> visiveis</small>
                    </div>
                    <div class="card-body">
                        <div class="row g-3 similares-grid">
                            <div class="col-12 col-sm-6 col-lg-3">
                                <div class="card h-100">
                                    <img src="exibir.php?img=<?= urlencode($original) ?>" class="imagem-padrao imagem-ampliavel" alt="Original" data-legenda="<?= htmlspecialchars($infoOriginal['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                    <div class="card-body p-2">
                                        <small class="text-success">Original preservada</small><br>
                                        <small><strong>Original</strong></small><br>
                                        <small class="card-meta">Nome: <?= htmlspecialchars($infoOriginal['nome'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                        <small class="card-meta">MIME: <?= htmlspecialchars($infoOriginal['mime'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                        <small class="card-meta">Resolucao: <?= htmlspecialchars($infoOriginal['resolucao'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                        <small class="card-meta">Tamanho: <?= htmlspecialchars($infoOriginal['tamanho'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                        <small class="card-meta">Modificado: <?= htmlspecialchars($infoOriginal['modificado_em'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                        <small class="card-meta card-caminho">Caminho: <?= htmlspecialchars($infoOriginal['caminho'], ENT_QUOTES, 'UTF-8') ?></small>
                                    </div>
                                </div>
                            </div>

                            <?php foreach ($similares as $s): ?>
                                <?php
                                $infoSimilar = $mapInfoSimilares[$s['arquivo']] ?? obterInfoImagem($s['arquivo']);
                                $isMaior = $maxBytes > 0 && $infoSimilar['tamanho_bytes'] === $maxBytes;
                                $isRecente = $maxTs > 0 && $infoSimilar['modificado_ts'] === $maxTs;
                                $distanciaAtual = (int) $s['distancia'];
                                ?>

                                <div class="col-12 col-sm-6 col-lg-3 similar-item" data-distancia="<?= $distanciaAtual ?>" data-bytes="<?= (int) $infoSimilar['tamanho_bytes'] ?>" data-timestamp="<?= (int) $infoSimilar['modificado_ts'] ?>" data-ordem="<?= (int) $distanciaAtual ?>">
                                    <div class="card h-100 <?= ($isMaior || $isRecente) ? 'card-destaque' : '' ?>">
                                        <img src="exibir.php?img=<?= urlencode($s['arquivo']) ?>" class="imagem-padrao imagem-ampliavel" alt="Similar" data-legenda="<?= htmlspecialchars($infoSimilar['nome'], ENT_QUOTES, 'UTF-8') ?>">
                                        <div class="card-body p-2">
                                            <div class="form-check mb-1">
                                                <input class="form-check-input seletor-exclusao" type="checkbox" name="excluir[]" value="<?= htmlspecialchars($s['arquivo'], ENT_QUOTES, 'UTF-8') ?>" id="img-<?= md5($s['arquivo']) ?>">
                                                <label class="form-check-label" for="img-<?= md5($s['arquivo']) ?>"><small>Selecionar</small></label>
                                            </div>

                                            <?php if ($isMaior): ?>
                                                <span class="badge bg-success">Maior arquivo</span>
                                            <?php endif; ?>
                                            <?php if ($isRecente): ?>
                                                <span class="badge bg-info text-dark">Mais recente</span>
                                            <?php endif; ?>

                                            <div class="mt-1">
                                                <small class="card-meta">Distancia: <?= $distanciaAtual ?></small><br>
                                                <small class="card-meta">Nome: <?= htmlspecialchars($infoSimilar['nome'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                                <small class="card-meta">MIME: <?= htmlspecialchars($infoSimilar['mime'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                                <small class="card-meta">Resolucao: <?= htmlspecialchars($infoSimilar['resolucao'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                                <small class="card-meta">Tamanho: <?= htmlspecialchars($infoSimilar['tamanho'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                                <small class="card-meta">Modificado: <?= htmlspecialchars($infoSimilar['modificado_em'], ENT_QUOTES, 'UTF-8') ?></small><br>
                                                <small class="card-meta card-caminho">Caminho: <?= htmlspecialchars($infoSimilar['caminho'], ENT_QUOTES, 'UTF-8') ?></small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>

            <div class="d-flex justify-content-end mb-4">
                <button type="submit" class="btn btn-danger">Excluir selecionadas</button>
            </div>
            </form>
        </section>
    <?php endif; ?>
    </section>

    <section class="painel-operacao <?= $abaAtiva === 'compactar' ? 'ativo' : '' ?>" id="painelOperacaoCompactar" data-operacao="compactar">
        <div class="panel p-4 mb-4 fade-in">
            <h2 class="h5 mb-3">Painel de compactacao</h2>
            <form method="POST" class="row g-3 align-items-end" id="formCompactacao" onsubmit="return iniciarCompactacaoVisual(event);">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="acao" value="compactar">

                <div class="col-12 col-lg-7">
                    <label class="form-label fw-semibold" for="diretorioCompactar">Diretorio das imagens</label>
                    <div class="input-group">
                        <input type="text" id="diretorioCompactar" name="diretorio" class="form-control" required placeholder="C:/imagens" value="<?= htmlspecialchars($diretorioAtual, ENT_QUOTES, 'UTF-8') ?>">
                        <button type="button" class="btn btn-outline-secondary btn-selecionar-pasta" data-input-destino="diretorioCompactar">Selecionar pasta</button>
                    </div>
                </div>

                <div class="col-12 col-md-4 col-lg-3">
                    <label class="form-label fw-semibold" for="nivelCompactacao">Nivel de compactacao</label>
                    <select id="nivelCompactacao" name="nivel_compactacao" class="form-select">
                        <option value="leve" <?= $nivelCompactacaoAtual === 'leve' ? 'selected' : '' ?>>Leve</option>
                        <option value="medio" <?= $nivelCompactacaoAtual === 'medio' ? 'selected' : '' ?>>Medio</option>
                        <option value="alto" <?= $nivelCompactacaoAtual === 'alto' ? 'selected' : '' ?>>Alto</option>
                    </select>
                </div>

                <div class="col-12 col-md-4 col-lg-2 d-grid">
                    <button class="btn btn-primary btn-analise" type="submit" id="btnCompactarExecutar" onclick="return confirm('Gerar imagens compactadas com sufixo _compress neste diretorio?');">Compactar</button>
                </div>

                <div class="col-12 progress-analise" id="progressCompactacaoWrap">
                    <div class="d-flex justify-content-between mb-1">
                        <small class="fw-semibold">Processando compactacao...</small>
                        <small id="progressCompactacaoTexto">0%</small>
                    </div>
                    <div class="progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="progressCompactacaoBarraWrap">
                        <div class="progress-bar progress-bar-striped progress-bar-animated" id="progressCompactacaoBarra" style="width: 0%"></div>
                    </div>
                    <div class="small mt-2" id="statusCompactacaoTexto">Preparando compactacao...</div>
                    <div class="detalhes-progresso" id="detalhesCompactacaoTexto">Aguardando inicio.</div>
                </div>

                <div class="col-12">
                    <div class="alert alert-light border mb-0">
                        O arquivo original e preservado. A saida e gerada com o mesmo nome e sufixo _compress antes da extensao, por exemplo: foto.jpg vira foto_compress.jpg.
                    </div>
                </div>
            </form>
        </div>
    </section>

    <section class="painel-operacao <?= $abaAtiva === 'config' ? 'ativo' : '' ?>" id="painelOperacaoConfig" data-operacao="config">
        <div class="panel painel-placeholder fade-in">
            <h2>Config</h2>
            <p class="mb-3">Resumo das protecoes habilitadas no ambiente atual.</p>
            <ul class="mb-0">
                <li>Autenticacao: <?= $autenticacaoObrigatoria ? 'ativa' : 'desativada' ?></li>
                <li>Diretorios permitidos: <?= restricaoDiretoriosAtiva() ? htmlspecialchars(implode(' | ', obterDiretoriosBasePermitidos()), ENT_QUOTES, 'UTF-8') : 'nao configurados; o sistema aceita qualquer pasta acessivel pelo PHP' ?></li>
                <li>Cookies de sessao: `HttpOnly`, `SameSite=Lax` e `Secure` quando acessado em HTTPS</li>
                <li>Cabecalhos de seguranca HTTP: ativos</li>
            </ul>
        </div>
    </section>

    <section class="painel-operacao <?= $abaAtiva === 'renomear' ? 'ativo' : '' ?>" id="painelOperacaoRenomear" data-operacao="renomear">
        <div class="panel painel-placeholder fade-in">
            <h2>Renomear</h2>
            <p>Area reservada para recursos futuros de renomeacao.</p>
        </div>
    </section>
</main>

<div class="seletor-pasta-overlay" id="seletorPastaOverlay" aria-hidden="true">
    <div class="seletor-pasta-modal" role="dialog" aria-modal="true" aria-label="Selecionar pasta">
        <div class="seletor-pasta-topo">
            <h3>Selecionar pasta</h3>
            <p>Navegue pelas pastas e escolha o diretorio que deseja usar.</p>
        </div>

        <div class="seletor-pasta-barra">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnSeletorPastaVoltar">Voltar</button>
            <div class="seletor-pasta-caminho" id="seletorPastaAtual">Raizes do sistema</div>
            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnSeletorPastaFechar">Fechar</button>
        </div>

        <div class="seletor-pasta-corpo">
            <div class="seletor-pasta-lista" id="seletorPastaLista"></div>
        </div>

        <div class="seletor-pasta-rodape">
            <div class="seletor-pasta-caminho" id="seletorPastaSelecionada">Selecione uma pasta na lista.</div>
            <button type="button" class="btn btn-primary" id="btnSeletorPastaConfirmar">Usar esta pasta</button>
        </div>
    </div>
</div>

<div class="lightbox-overlay" id="lightboxOverlay" aria-hidden="true">
    <div class="lightbox-conteudo" role="dialog" aria-modal="true" aria-label="Imagem ampliada">
        <div class="lightbox-topo">
            <button type="button" id="btnFecharLightbox">Fechar</button>
        </div>
        <img src="" alt="Visualizacao ampliada" class="lightbox-imagem" id="lightboxImagem">
        <div class="lightbox-legenda" id="lightboxLegenda"></div>
    </div>
</div>

<script>
function marcarTodos(marcar) {
    var checks = document.querySelectorAll('.seletor-exclusao');
    checks.forEach(function (c) {
        c.checked = marcar;
    });
}

function appendDuplicidadeTempoReal(entrada) {
    var painel = document.getElementById('painelDuplicidadesTempoReal');
    var lista = document.getElementById('listaDuplicidadesTempoReal');
    if (!painel || !lista) {
        return;
    }

    painel.style.display = 'block';
    var item = document.createElement('li');

    if (entrada && typeof entrada === 'object') {
        var original = String(entrada.original || '');
        var similar = String(entrada.similar || '');
        var distancia = Number(entrada.distancia || 0);

        var caixa = document.createElement('div');
        caixa.className = 'preview-duplicidade-item';

        var thumbOriginal = document.createElement('img');
        thumbOriginal.className = 'preview-duplicidade-thumb imagem-ampliavel';
        thumbOriginal.loading = 'lazy';
        thumbOriginal.alt = 'Preview da imagem original';
        thumbOriginal.src = 'exibir.php?img=' + encodeURIComponent(original);
        thumbOriginal.dataset.legenda = obterNomeArquivo(original);

        var thumbSimilar = document.createElement('img');
        thumbSimilar.className = 'preview-duplicidade-thumb imagem-ampliavel';
        thumbSimilar.loading = 'lazy';
        thumbSimilar.alt = 'Preview da imagem similar';
        thumbSimilar.src = 'exibir.php?img=' + encodeURIComponent(similar);
        thumbSimilar.dataset.legenda = obterNomeArquivo(similar);

        var meta = document.createElement('div');
        meta.className = 'preview-duplicidade-meta';

        var linha1 = document.createElement('strong');
        linha1.textContent = obterNomeArquivo(original) + ' ~ ' + obterNomeArquivo(similar);

        var linha2 = document.createElement('small');
        linha2.textContent = 'Distancia: ' + distancia;

        meta.appendChild(linha1);
        meta.appendChild(linha2);
        caixa.appendChild(thumbOriginal);
        caixa.appendChild(thumbSimilar);
        caixa.appendChild(meta);
        item.appendChild(caixa);
    } else {
        item.textContent = String(entrada || 'Duplicidade encontrada.');
    }

    lista.prepend(item);

    while (lista.children.length > 140) {
        lista.removeChild(lista.lastChild);
    }

    var lightboxOverlay = document.getElementById('lightboxOverlay');
    var lightboxImagem = document.getElementById('lightboxImagem');
    var lightboxLegenda = document.getElementById('lightboxLegenda');

    if (lightboxOverlay && lightboxImagem && lightboxLegenda) {
        item.querySelectorAll('.imagem-ampliavel').forEach(function (miniatura) {
            miniatura.addEventListener('click', function () {
                lightboxOverlay.classList.add('ativo');
                lightboxOverlay.setAttribute('aria-hidden', 'false');
                lightboxImagem.src = miniatura.src;
                lightboxLegenda.textContent = miniatura.dataset.legenda || miniatura.alt || '';
            });
        });
    }
}

function obterNomeArquivo(caminho) {
    if (!caminho) {
        return '';
    }

    var normalizado = String(caminho).replace(/\\/g, '/');
    var partes = normalizado.split('/');
    return partes[partes.length - 1] || normalizado;
}

function enviarAnaliseModoCompatibilidade(form, status, detalhes, btn, btnCompactar) {
    if (!form) {
        return false;
    }

    if (status) {
        status.textContent = 'Streaming indisponivel. Continuando em modo compatibilidade...';
    }
    if (detalhes) {
        detalhes.textContent = 'A analise continua ativa sem atualizacao em tempo real.';
    }

    var campoAcao = form.querySelector('input[name="acao_fallback"]');
    if (!campoAcao) {
        campoAcao = document.createElement('input');
        campoAcao.type = 'hidden';
        campoAcao.name = 'acao_fallback';
        form.appendChild(campoAcao);
    }
    campoAcao.value = 'analisar';

    var campoAcaoReal = form.querySelector('input[name="acao"]');
    if (!campoAcaoReal) {
        campoAcaoReal = document.createElement('input');
        campoAcaoReal.type = 'hidden';
        campoAcaoReal.name = 'acao';
        form.appendChild(campoAcaoReal);
    }
    campoAcaoReal.value = 'analisar';

    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Analisando (compatibilidade)...';
    }
    if (btnCompactar) {
        btnCompactar.disabled = true;
    }

    form.submit();
    return true;
}

async function iniciarAnaliseVisual(evento) {
    if (!evento || !evento.target) {
        return true;
    }

    var submitter = evento.submitter;
    if (!submitter || submitter.value !== 'analisar') {
        return true;
    }

    evento.preventDefault();

    var form = evento.target;
    var wrap = document.getElementById('progressAnaliseWrap');
    var barra = document.getElementById('progressAnaliseBarra');
    var texto = document.getElementById('progressAnaliseTexto');
    var status = document.getElementById('statusAnaliseTexto');
    var detalhes = document.getElementById('detalhesProgressoTexto');
    var btn = document.getElementById('btnAnalisar');
    var btnCompactar = document.getElementById('btnCompactar');
    var progressWrap = document.getElementById('progressAnaliseBarraWrap');
    var painelDuplicidades = document.getElementById('painelDuplicidadesTempoReal');
    var listaDuplicidades = document.getElementById('listaDuplicidadesTempoReal');

    if (!wrap || !barra || !texto || !btn || !progressWrap || !form) {
        return true;
    }

    wrap.style.display = 'block';
    if (painelDuplicidades) {
        painelDuplicidades.style.display = 'block';
    }
    if (listaDuplicidades) {
        listaDuplicidades.innerHTML = '';
    }

    btn.disabled = true;
    if (btnCompactar) {
        btnCompactar.disabled = true;
    }
    btn.textContent = 'Analisando...';
    barra.style.width = '2%';
    texto.textContent = '2%';
    progressWrap.setAttribute('aria-valuenow', '2');
    if (status) {
        status.textContent = 'Iniciando analise...';
    }
    if (detalhes) {
        detalhes.textContent = 'Preparando leitura das imagens...';
    }

    var dadosBase = new FormData(form);

    async function requisitarLote(acaoLote) {
        var dados = new FormData();
        dadosBase.forEach(function (valor, chave) {
            dados.append(chave, valor);
        });
        dados.set('acao', acaoLote);

        var resposta = await fetch('index.php', {
            method: 'POST',
            body: dados,
            headers: {
                'X-Requested-With': 'fetch'
            }
        });

        if (!resposta.ok) {
            throw new Error('Falha ao processar lote de analise.');
        }

        return await resposta.json();
    }

    function atualizarTelaLote(retorno) {
        var p = Number(retorno.percentual || 0);
        p = Math.max(0, Math.min(100, p));

        barra.style.width = p + '%';
        texto.textContent = p + '%';
        progressWrap.setAttribute('aria-valuenow', String(p));

        if (status) {
            status.textContent = retorno.mensagem || 'Processando analise em lotes...';
        }

        if (detalhes) {
            var processados = Number(retorno.processados || 0);
            var total = Number(retorno.total || 0);
            detalhes.textContent = (retorno.detalhes || 'Lote em execucao')
                + ' | processados: ' + processados + '/' + total
                + ' | grupos: ' + Number(retorno.grupos || 0)
                + ' | similares: ' + Number(retorno.similares || 0);
        }

        if (Array.isArray(retorno.duplicatas)) {
            retorno.duplicatas.forEach(function (dup) {
                appendDuplicidadeTempoReal(dup);
            });
        }
    }

    try {
        var retorno = await requisitarLote('analisar_lote_iniciar');

        while (true) {
            if (!retorno || retorno.ok === false) {
                throw new Error(retorno && retorno.mensagem ? retorno.mensagem : 'Erro ao analisar imagens em lotes.');
            }

            atualizarTelaLote(retorno);

            if (retorno.done) {
                barra.style.width = '100%';
                texto.textContent = '100%';
                progressWrap.setAttribute('aria-valuenow', '100');
                if (status) {
                    status.textContent = 'Analise concluida. Atualizando painel...';
                }
                window.location.href = retorno.redirect || 'index.php';
                break;
            }

            retorno = await requisitarLote('analisar_lote_proximo');
        }
    } catch (erro) {
        enviarAnaliseModoCompatibilidade(form, status, detalhes, btn, btnCompactar);
    }

    return false;
}

async function iniciarCompactacaoVisual(evento) {
    if (!evento || !evento.target) {
        return true;
    }

    var form = evento.target;
    if (!form || form.id !== 'formCompactacao') {
        return true;
    }

    evento.preventDefault();

    var wrap = document.getElementById('progressCompactacaoWrap');
    var barra = document.getElementById('progressCompactacaoBarra');
    var texto = document.getElementById('progressCompactacaoTexto');
    var status = document.getElementById('statusCompactacaoTexto');
    var detalhes = document.getElementById('detalhesCompactacaoTexto');
    var progressWrap = document.getElementById('progressCompactacaoBarraWrap');
    var btn = document.getElementById('btnCompactarExecutar');

    if (!wrap || !barra || !texto || !status || !detalhes || !progressWrap || !btn) {
        return true;
    }

    wrap.style.display = 'block';
    barra.style.width = '2%';
    texto.textContent = '2%';
    progressWrap.setAttribute('aria-valuenow', '2');
    status.textContent = 'Iniciando compactacao...';
    detalhes.textContent = 'Preparando leitura das imagens...';
    btn.disabled = true;
    btn.textContent = 'Compactando...';

    var dadosBase = new FormData(form);

    function aguardarRepaint() {
        return new Promise(function (resolve) {
            window.requestAnimationFrame(function () {
                resolve();
            });
        });
    }

    async function requisitarLote(acaoLote) {
        var dados = new FormData();
        dadosBase.forEach(function (valor, chave) {
            dados.append(chave, valor);
        });
        dados.set('acao', acaoLote);

        var resposta = await fetch('index.php', {
            method: 'POST',
            body: dados,
            headers: {
                'X-Requested-With': 'fetch'
            }
        });

        if (!resposta.ok) {
            throw new Error('Falha ao processar lote de compactacao.');
        }

        return await resposta.json();
    }

    function atualizarTela(retorno) {
        var p = Number(retorno.percentual || 0);
        p = Math.max(0, Math.min(100, p));

        barra.style.width = p + '%';
        texto.textContent = p + '%';
        progressWrap.setAttribute('aria-valuenow', String(p));
        status.textContent = retorno.mensagem || 'Compactando imagens...';

        detalhes.textContent = (retorno.detalhes || 'Lote em execucao')
            + ' | processados: ' + Number(retorno.processados || 0) + '/' + Number(retorno.total || 0)
            + ' | compactadas: ' + Number(retorno.compactadas || 0)
            + ' | sem ganho: ' + Number(retorno.sem_ganho || 0)
            + ' | falhas: ' + Number(retorno.falhas || 0)
            + ' | economia: ' + String(retorno.economia_total_formatada || '0 B');
    }

    try {
        var retorno = await requisitarLote('compactar_lote_iniciar');

        while (true) {
            if (!retorno || retorno.ok === false) {
                throw new Error(retorno && retorno.mensagem ? retorno.mensagem : 'Erro ao compactar imagens em lotes.');
            }

            atualizarTela(retorno);
            await aguardarRepaint();

            if (retorno.done) {
                barra.style.width = '100%';
                texto.textContent = '100%';
                progressWrap.setAttribute('aria-valuenow', '100');
                status.textContent = 'Compactacao concluida. Atualizando painel...';
                window.location.href = retorno.redirect || 'index.php';
                break;
            }

            await new Promise(function (resolve) { setTimeout(resolve, 30); });
            retorno = await requisitarLote('compactar_lote_proximo');
        }
    } catch (erro) {
        var campoAcao = form.querySelector('input[name="acao"]');
        if (campoAcao) {
            campoAcao.value = 'compactar';
        }
        btn.disabled = true;
        btn.textContent = 'Compactando (compatibilidade)...';
        status.textContent = 'Progresso em tempo real indisponivel. Continuando em modo compatibilidade...';
        detalhes.textContent = 'A compactacao continua ativa sem atualizacao visual em tempo real.';
        form.submit();
    }

    return false;
}

function configurarLightbox() {
    var overlay = document.getElementById('lightboxOverlay');
    var img = document.getElementById('lightboxImagem');
    var legenda = document.getElementById('lightboxLegenda');
    var btnFechar = document.getElementById('btnFecharLightbox');

    if (!overlay || !img || !legenda || !btnFechar) {
        return;
    }

    function fecharLightbox() {
        overlay.classList.remove('ativo');
        overlay.setAttribute('aria-hidden', 'true');
        img.src = '';
        legenda.textContent = '';
    }

    btnFechar.addEventListener('click', fecharLightbox);

    overlay.addEventListener('click', function (e) {
        if (e.target === overlay) {
            fecharLightbox();
        }
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            fecharLightbox();
        }
    });

    document.querySelectorAll('.imagem-ampliavel').forEach(function (miniatura) {
        miniatura.addEventListener('click', function () {
            overlay.classList.add('ativo');
            overlay.setAttribute('aria-hidden', 'false');
            img.src = miniatura.src;
            legenda.textContent = miniatura.dataset.legenda || miniatura.alt || '';
        });
    });
}

function configurarMenuOperacoes() {
    var menu = document.querySelector('.menu-operacoes');
    var botoes = document.querySelectorAll('.menu-operacoes-item');
    var paineis = document.querySelectorAll('.painel-operacao');
    var flashMensagem = document.getElementById('flashMensagem');

    if (!botoes.length || !paineis.length) {
        return;
    }

    function ativarOperacao(operacao) {
        botoes.forEach(function (botao) {
            botao.classList.toggle('ativo', botao.dataset.operacao === operacao);
        });

        paineis.forEach(function (painel) {
            painel.classList.toggle('ativo', painel.dataset.operacao === operacao);
        });

        if (flashMensagem) {
            flashMensagem.classList.toggle('d-none', flashMensagem.dataset.flashAba !== operacao);
        }
    }

    botoes.forEach(function (botao) {
        botao.addEventListener('click', function () {
            ativarOperacao(botao.dataset.operacao || 'comparar');
        });
    });

    ativarOperacao(menu && menu.dataset.abaInicial ? menu.dataset.abaInicial : 'comparar');
}

function configurarSeletorPastas() {
    var overlay = document.getElementById('seletorPastaOverlay');
    var lista = document.getElementById('seletorPastaLista');
    var atual = document.getElementById('seletorPastaAtual');
    var selecionada = document.getElementById('seletorPastaSelecionada');
    var btnFechar = document.getElementById('btnSeletorPastaFechar');
    var btnVoltar = document.getElementById('btnSeletorPastaVoltar');
    var btnConfirmar = document.getElementById('btnSeletorPastaConfirmar');
    var botoesAbrir = document.querySelectorAll('.btn-selecionar-pasta');
    var csrf = document.querySelector('input[name="csrf_token"]');

    if (!overlay || !lista || !atual || !selecionada || !btnFechar || !btnVoltar || !btnConfirmar || !botoesAbrir.length || !csrf) {
        return;
    }

    var caminhoAtual = '';
    var inputDestino = null;

    function fechar() {
        overlay.classList.remove('ativo');
        overlay.setAttribute('aria-hidden', 'true');
    }

    function abrir() {
        overlay.classList.add('ativo');
        overlay.setAttribute('aria-hidden', 'false');
    }

    function definirSelecionada(caminho) {
        caminhoAtual = caminho || '';
        selecionada.textContent = caminhoAtual ? 'Selecionada: ' + caminhoAtual : 'Selecione uma pasta na lista.';
    }

    function renderizarMensagemLista(texto) {
        lista.innerHTML = '';
        var aviso = document.createElement('div');
        aviso.className = 'seletor-pasta-vazio';
        aviso.textContent = String(texto || '');
        lista.appendChild(aviso);
    }

    async function carregarDiretorios(caminho) {
        renderizarMensagemLista('Carregando pastas...');

        var dados = new FormData();
        dados.set('acao', 'listar_diretorios');
        dados.set('csrf_token', csrf.value);
        dados.set('diretorio_navegacao', caminho || '');

        var resposta = await fetch('index.php', {
            method: 'POST',
            body: dados,
            headers: {
                'X-Requested-With': 'fetch'
            }
        });

        if (!resposta.ok) {
            throw new Error('Falha ao listar diretorios.');
        }

        var json = await resposta.json();
        if (!json.ok) {
            throw new Error(json.mensagem || 'Nao foi possivel listar diretorios.');
        }

        atual.textContent = json.atual || 'Raizes do sistema';
        btnVoltar.disabled = !json.atual;
        btnVoltar.dataset.destino = json.pai || '';
        definirSelecionada(json.atual || '');

        lista.innerHTML = '';
        if (!Array.isArray(json.itens) || !json.itens.length) {
            renderizarMensagemLista('Nenhuma subpasta disponivel neste nivel.');
            return;
        }

        json.itens.forEach(function (item) {
            var linha = document.createElement('div');
            linha.className = 'seletor-pasta-item';

            var info = document.createElement('div');
            info.innerHTML = ''
                + '<div class="seletor-pasta-item-titulo"><span class="seletor-pasta-icone">📁</span><span>' + String(item.nome || item.caminho || '') + '</span></div>'
                + '<div class="seletor-pasta-caminho">' + String(item.caminho || '') + '</div>';

            info.innerHTML = '';

            var titulo = document.createElement('div');
            titulo.className = 'seletor-pasta-item-titulo';

            var icone = document.createElement('span');
            icone.className = 'seletor-pasta-icone';
            icone.textContent = 'Pasta';

            var nome = document.createElement('span');
            nome.textContent = String(item.nome || item.caminho || '');

            var caminhoInfo = document.createElement('div');
            caminhoInfo.className = 'seletor-pasta-caminho';
            caminhoInfo.textContent = String(item.caminho || '');

            titulo.appendChild(icone);
            titulo.appendChild(nome);
            info.appendChild(titulo);
            info.appendChild(caminhoInfo);

            var acoes = document.createElement('div');
            acoes.className = 'seletor-pasta-acoes';

            var btnEntrar = document.createElement('button');
            btnEntrar.type = 'button';
            btnEntrar.className = 'btn btn-outline-secondary btn-sm';
            btnEntrar.textContent = 'Entrar';
            btnEntrar.addEventListener('click', function () {
                carregarDiretorios(String(item.caminho || ''));
            });

            var btnSelecionar = document.createElement('button');
            btnSelecionar.type = 'button';
            btnSelecionar.className = 'btn btn-primary btn-sm';
            btnSelecionar.textContent = 'Selecionar';
            btnSelecionar.addEventListener('click', function () {
                definirSelecionada(String(item.caminho || ''));
            });

            acoes.appendChild(btnEntrar);
            acoes.appendChild(btnSelecionar);
            linha.appendChild(info);
            linha.appendChild(acoes);
            lista.appendChild(linha);
        });
    }

    botoesAbrir.forEach(function (botao) {
        botao.addEventListener('click', function () {
            var idDestino = botao.dataset.inputDestino || '';
            inputDestino = idDestino ? document.getElementById(idDestino) : null;
            var caminhoInicial = inputDestino && inputDestino.value ? inputDestino.value : '';
            abrir();
            carregarDiretorios(caminhoInicial).catch(function (erro) {
                renderizarMensagemLista(erro.message || 'Erro ao carregar diretorios.');
            });
        });
    });

    btnVoltar.addEventListener('click', function () {
        carregarDiretorios(btnVoltar.dataset.destino || '').catch(function (erro) {
            renderizarMensagemLista(erro.message || 'Erro ao voltar diretorio.');
        });
    });

    btnConfirmar.addEventListener('click', function () {
        if (inputDestino && caminhoAtual) {
            inputDestino.value = caminhoAtual;
        }
        fechar();
    });

    btnFechar.addEventListener('click', fechar);
    overlay.addEventListener('click', function (evento) {
        if (evento.target === overlay) {
            fechar();
        }
    });
}

function aplicarFiltroEOrdenacao() {
    var inputFiltro = document.getElementById('filtroDistancia');
    var selectOrdenacao = document.getElementById('ordenacaoCards');
    var filtroHidden = document.getElementById('filtroDistanciaHidden');
    var ordenacaoHidden = document.getElementById('ordenacaoCardsHidden');

    if (!inputFiltro || !selectOrdenacao) {
        return;
    }

    var limite = parseInt(inputFiltro.value, 10);
    if (Number.isNaN(limite)) {
        limite = 64;
    }

    limite = Math.max(0, Math.min(64, limite));
    inputFiltro.value = limite;
    if (filtroHidden) {
        filtroHidden.value = String(limite);
    }

    var ordenacao = selectOrdenacao.value;
    if (ordenacaoHidden) {
        ordenacaoHidden.value = ordenacao;
    }
    var grids = document.querySelectorAll('.similares-grid');

    grids.forEach(function (grid) {
        var itens = Array.prototype.slice.call(grid.querySelectorAll('.similar-item'));

        itens.forEach(function (item) {
            var dist = Number(item.dataset.distancia || 0);
            item.classList.toggle('d-none', dist > limite);
        });

        itens.sort(function (a, b) {
            var aBytes = Number(a.dataset.bytes || 0);
            var bBytes = Number(b.dataset.bytes || 0);
            var aTs = Number(a.dataset.timestamp || 0);
            var bTs = Number(b.dataset.timestamp || 0);

            if (ordenacao === 'tamanho_desc') {
                return bBytes - aBytes;
            }
            if (ordenacao === 'tamanho_asc') {
                return aBytes - bBytes;
            }
            if (ordenacao === 'distancia_asc') {
                var aDist = Number(a.dataset.distancia || 0);
                var bDist = Number(b.dataset.distancia || 0);
                return aDist - bDist;
            }
            if (ordenacao === 'data_desc') {
                return bTs - aTs;
            }
            if (ordenacao === 'data_asc') {
                return aTs - bTs;
            }

            return 0;
        });

        itens.forEach(function (item) {
            grid.appendChild(item);
        });

        var visiveis = itens.filter(function (item) {
            return !item.classList.contains('d-none');
        }).length;

        var cardGrupo = grid.closest('.grupo-card');
        if (!cardGrupo) {
            return;
        }

        var contador = cardGrupo.querySelector('.contador-visiveis');
        if (contador) {
            contador.textContent = visiveis + ' visiveis';
        }
    });
}

document.addEventListener('DOMContentLoaded', function () {
    var inputFiltro = document.getElementById('filtroDistancia');
    var selectOrdenacao = document.getElementById('ordenacaoCards');

    if (selectOrdenacao) {
        selectOrdenacao.value = '<?= htmlspecialchars($ordenacaoAtual, ENT_QUOTES, 'UTF-8') ?>';
    }

    if (inputFiltro) {
        inputFiltro.addEventListener('input', aplicarFiltroEOrdenacao);
        inputFiltro.addEventListener('change', aplicarFiltroEOrdenacao);
    }

    if (selectOrdenacao) {
        selectOrdenacao.addEventListener('change', aplicarFiltroEOrdenacao);
    }

    aplicarFiltroEOrdenacao();
    configurarLightbox();
    configurarMenuOperacoes();
    configurarSeletorPastas();
});
</script>
</body>
</html>
