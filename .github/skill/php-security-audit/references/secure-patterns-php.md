# Padrões Seguros de Código PHP — Snippets Prontos

## Conexão PDO Segura

```php
<?php
// config/database.php
function getPDO(): PDO {
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false, // CRÍTICO: false força prepared statements reais
        PDO::MYSQL_ATTR_SSL_CA       => '/path/to/ca-cert.pem', // se usar SSL
    ];
    return new PDO($dsn, DB_USER, DB_PASS, $options);
}
```

---

## Autenticação Segura Completa

```php
<?php
// login.php

function login(string $email, string $password, PDO $pdo): bool {
    // 1. Buscar usuário por email (coluna indexada, não senhas)
    $stmt = $pdo->prepare(
        "SELECT id, password_hash, role, failed_attempts, locked_until 
         FROM users WHERE email = :email AND active = 1 LIMIT 1"
    );
    $stmt->execute([':email' => $email]);
    $user = $stmt->fetch();

    // 2. Mesma resposta para usuário inexistente e senha errada (evita enumeração)
    if (!$user) {
        // Timing attack prevention: roda hash mesmo sem usuário
        password_verify($password, '$argon2id$v=19$m=65536,t=4,p=1$fake');
        return false;
    }

    // 3. Verificar bloqueio por tentativas
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        throw new RuntimeException('Conta temporariamente bloqueada. Tente novamente mais tarde.');
    }

    // 4. Verificar senha
    if (!password_verify($password, $user['password_hash'])) {
        // Incrementar falhas
        $pdo->prepare("UPDATE users SET failed_attempts = failed_attempts + 1,
            locked_until = IF(failed_attempts >= 4, DATE_ADD(NOW(), INTERVAL 15 MINUTE), locked_until)
            WHERE id = :id")->execute([':id' => $user['id']]);
        return false;
    }

    // 5. Resetar tentativas falhas
    $pdo->prepare("UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login = NOW() WHERE id = :id")
        ->execute([':id' => $user['id']]);

    // 6. Regenerar sessão (previne session fixation)
    session_regenerate_id(true);

    // 7. Armazenar apenas o mínimo necessário na sessão
    $_SESSION['user_id']   = $user['id'];
    $_SESSION['user_role'] = $user['role'];
    $_SESSION['logged_at'] = time();

    // 8. Rehash se necessário (atualiza custo automaticamente)
    if (password_needs_rehash($user['password_hash'], PASSWORD_ARGON2ID)) {
        $newHash = password_hash($password, PASSWORD_ARGON2ID);
        $pdo->prepare("UPDATE users SET password_hash = :hash WHERE id = :id")
            ->execute([':hash' => $newHash, ':id' => $user['id']]);
    }

    return true;
}
```

---

## Middleware de Autenticação / Autorização

```php
<?php
// middleware/auth.php

function requireAuth(): void {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();

    // Timeout de sessão (30 minutos de inatividade)
    $timeout = 1800;
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
        session_unset();
        session_destroy();
        header('Location: /login.php?reason=timeout');
        exit;
    }
    $_SESSION['last_activity'] = time();

    if (empty($_SESSION['user_id'])) {
        header('Location: /login.php');
        exit; // SEMPRE exit após redirect
    }
}

function requireRole(string $role): void {
    requireAuth();
    if ($_SESSION['user_role'] !== $role) {
        http_response_code(403);
        include '403.php';
        exit;
    }
}

// Uso:
// requireAuth();           // qualquer usuário logado
// requireRole('admin');    // apenas admins
```

---

## CSRF Token — Geração e Verificação

```php
<?php
// helpers/csrf.php

function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrfToken(), ENT_QUOTES, 'UTF-8') . '">';
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        die(json_encode(['error' => 'CSRF token inválido']));
    }
}

// No formulário HTML:
// echo csrfField();

// No processamento POST:
// verifyCsrf();
```

---

## Output Seguro — Prevenção de XSS

```php
<?php
// helpers/output.php

/**
 * Escapa para uso em HTML (entre tags)
 */
function e(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Escapa para uso em atributos HTML
 */
function eAttr(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Escapa para uso em JavaScript (dentro de strings JS)
 */
function eJs(string $value): string {
    return json_encode($value, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
}

// Uso:
// <p><?= e($user['nome']) ?></p>
// <input value="<?= eAttr($user['email']) ?>">
// <script>var name = <?= eJs($user['nome']) ?>;</script>
```

---

## Upload Seguro de Arquivos

```php
<?php
// helpers/upload.php

function uploadImagem(array $file, string $destDir): string {
    // 1. Verificar erro de upload
    if ($file['error'] !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Erro no upload: ' . $file['error']);
    }

    // 2. Tamanho máximo (5MB)
    $maxSize = 5 * 1024 * 1024;
    if ($file['size'] > $maxSize) {
        throw new RuntimeException('Arquivo muito grande (máximo 5MB)');
    }

    // 3. Verificar MIME real (não o informado pelo cliente)
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime  = $finfo->file($file['tmp_name']);
    $allowedMimes = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/gif'  => 'gif',
        'image/webp' => 'webp',
    ];

    if (!isset($allowedMimes[$mime])) {
        throw new RuntimeException('Tipo de arquivo não permitido');
    }

    // 4. Verificar assinatura de bytes (magic bytes) para imagens
    $imageInfo = @getimagesize($file['tmp_name']);
    if ($imageInfo === false) {
        throw new RuntimeException('Arquivo não é uma imagem válida');
    }

    // 5. Nome aleatório — nunca usar o nome original
    $ext      = $allowedMimes[$mime];
    $filename = bin2hex(random_bytes(16)) . '.' . $ext;
    $destPath = rtrim($destDir, '/') . '/' . $filename;

    // 6. Mover arquivo
    if (!move_uploaded_file($file['tmp_name'], $destPath)) {
        throw new RuntimeException('Falha ao salvar arquivo');
    }

    return $filename;
}
```

---

## Headers de Segurança (PHP)

```php
<?php
// Colocar no início de todo request (bootstrap/index.php)

// Remove header que expõe versão do PHP
header_remove('X-Powered-By');

// Força HTTPS por 1 ano (HSTS)
header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');

// Previne clickjacking
header('X-Frame-Options: DENY');

// Previne MIME sniffing
header('X-Content-Type-Options: nosniff');

// Controla informações de referrer
header('Referrer-Policy: strict-origin-when-cross-origin');

// Limita permissões do browser
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');

// Content Security Policy (ajustar conforme necessidade)
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none';");
```

---

## Logout Seguro

```php
<?php
function logout(): void {
    session_start();
    
    // 1. Limpar dados da sessão
    $_SESSION = [];
    
    // 2. Destruir cookie de sessão
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }
    
    // 3. Destruir sessão no servidor
    session_destroy();
    
    // 4. Redirecionar
    header('Location: /login.php');
    exit;
}
```

---

## Configuração Segura de Sessão

```php
<?php
// Antes de session_start() — idealmente no php.ini ou .htaccess

ini_set('session.cookie_httponly', '1');      // JS não acessa o cookie
ini_set('session.cookie_secure', '1');        // Apenas HTTPS
ini_set('session.cookie_samesite', 'Strict'); // Proteção CSRF
ini_set('session.use_strict_mode', '1');      // Rejeita IDs externos
ini_set('session.cookie_lifetime', '0');      // Sessão de browser
ini_set('session.gc_maxlifetime', '1800');    // 30 min server-side
ini_set('session.use_only_cookies', '1');     // Sem session via URL
```

---

## Validação e Sanitização de Input

```php
<?php
// helpers/input.php

/**
 * Coleta input com tipo forçado e valor padrão
 */
function input(string $key, string $type = 'string', mixed $default = null): mixed {
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;

    return match($type) {
        'int'    => filter_var($value, FILTER_VALIDATE_INT) !== false ? (int)$value : $default,
        'float'  => filter_var($value, FILTER_VALIDATE_FLOAT) !== false ? (float)$value : $default,
        'email'  => filter_var($value, FILTER_VALIDATE_EMAIL) ?: $default,
        'url'    => filter_var($value, FILTER_VALIDATE_URL) ?: $default,
        'bool'   => filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default,
        'string' => is_string($value) ? trim($value) : $default,
        default  => $default,
    };
}

// Uso:
// $id    = input('id', 'int');
// $email = input('email', 'email');
// $nome  = input('nome', 'string');
```
