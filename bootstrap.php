<?php

function obterValorConfiguracaoAplicacao($nome, $padrao = '')
{
    $valor = getenv($nome);
    if ($valor === false && isset($_SERVER[$nome])) {
        $valor = $_SERVER[$nome];
    }

    return $valor === false ? $padrao : $valor;
}

function obterBooleanConfiguracaoAplicacao($nome, $padrao = false)
{
    $valor = obterValorConfiguracaoAplicacao($nome, null);
    if ($valor === null || $valor === '') {
        return (bool) $padrao;
    }

    $normalizado = strtolower(trim((string) $valor));
    return in_array($normalizado, ['1', 'true', 'on', 'yes', 'sim'], true);
}

function conexaoAtualUsaHttps()
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }

    $porta = isset($_SERVER['SERVER_PORT']) ? (int) $_SERVER['SERVER_PORT'] : 0;
    return $porta === 443;
}

function iniciarSessaoAplicacao()
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');

    $usaHttps = conexaoAtualUsaHttps();
    if ($usaHttps) {
        ini_set('session.cookie_secure', '1');
    }

    session_name('fotografias_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => '',
        'secure' => $usaHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    session_start();

    if (empty($_SESSION['sessao_iniciada'])) {
        session_regenerate_id(true);
        $_SESSION['sessao_iniciada'] = time();
    }
}

function enviarCabecalhosSegurancaAplicacao()
{
    if (headers_sent()) {
        return;
    }

    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: no-referrer');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; img-src 'self' data: blob:; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com data:; connect-src 'self'");
}

function obterDiretoriosBasePermitidos()
{
    static $cache = null;

    if ($cache !== null) {
        return $cache;
    }

    $bruto = trim((string) obterValorConfiguracaoAplicacao('APP_ALLOWED_BASE_DIRS', ''));
    if ($bruto === '') {
        $cache = [];
        return $cache;
    }

    $partes = preg_split('/[\r\n,;]+/', $bruto) ?: [];
    $bases = [];

    foreach ($partes as $parte) {
        $parte = trim($parte);
        if ($parte === '') {
            continue;
        }

        $real = realpath($parte);
        if ($real === false || !is_dir($real)) {
            continue;
        }

        $chave = DIRECTORY_SEPARATOR === '\\' ? strtolower($real) : $real;
        $bases[$chave] = rtrim($real, '\\/');
    }

    $cache = array_values($bases);
    return $cache;
}

function restricaoDiretoriosAtiva()
{
    return !empty(obterDiretoriosBasePermitidos());
}

function normalizarCaminhoRealAplicacao($caminho)
{
    if (!is_string($caminho) || trim($caminho) === '') {
        return null;
    }

    $real = realpath($caminho);
    return $real === false ? null : $real;
}

function caminhoDentroDeBasePermitida($caminhoReal, $baseReal)
{
    $caminhoComparacao = rtrim((string) $caminhoReal, '\\/');
    $baseComparacao = rtrim((string) $baseReal, '\\/');

    if (DIRECTORY_SEPARATOR === '\\') {
        $caminhoComparacao = strtolower($caminhoComparacao);
        $baseComparacao = strtolower($baseComparacao);
    }

    if ($caminhoComparacao === $baseComparacao) {
        return true;
    }

    return str_starts_with($caminhoComparacao . DIRECTORY_SEPARATOR, $baseComparacao . DIRECTORY_SEPARATOR);
}

function caminhoPermitidoAplicacao($caminho, $tipoEsperado = null)
{
    $real = normalizarCaminhoRealAplicacao($caminho);
    if ($real === null) {
        return false;
    }

    if ($tipoEsperado === 'dir' && !is_dir($real)) {
        return false;
    }

    if ($tipoEsperado === 'file' && !is_file($real)) {
        return false;
    }

    if (!restricaoDiretoriosAtiva()) {
        return true;
    }

    foreach (obterDiretoriosBasePermitidos() as $basePermitida) {
        if (caminhoDentroDeBasePermitida($real, $basePermitida)) {
            return true;
        }
    }

    return false;
}

function autenticacaoAplicacaoAtiva()
{
    return trim((string) obterValorConfiguracaoAplicacao('APP_ADMIN_PASSWORD_HASH', '')) !== '';
}

function obterUsuarioLoginAplicacao()
{
    $usuario = trim((string) obterValorConfiguracaoAplicacao('APP_ADMIN_USER', 'admin'));
    return $usuario !== '' ? $usuario : 'admin';
}

function autenticacaoAplicacaoValida($usuario, $senha)
{
    if (!autenticacaoAplicacaoAtiva()) {
        return true;
    }

    $usuarioEsperado = obterUsuarioLoginAplicacao();
    $hashEsperado = (string) obterValorConfiguracaoAplicacao('APP_ADMIN_PASSWORD_HASH', '');

    if (!hash_equals($usuarioEsperado, (string) $usuario)) {
        return false;
    }

    return $hashEsperado !== '' && password_verify((string) $senha, $hashEsperado);
}

function aplicacaoAutenticada()
{
    if (!autenticacaoAplicacaoAtiva()) {
        return true;
    }

    return !empty($_SESSION['autenticado']) && !empty($_SESSION['usuario_autenticado']);
}

function registrarAutenticacaoAplicacao($usuario)
{
    session_regenerate_id(true);
    $_SESSION['autenticado'] = true;
    $_SESSION['usuario_autenticado'] = (string) $usuario;
}

function encerrarAutenticacaoAplicacao()
{
    unset($_SESSION['autenticado'], $_SESSION['usuario_autenticado']);
    session_regenerate_id(true);
}
