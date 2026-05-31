# Checklist OWASP Top 10 — Adaptada para PHP

## A01:2021 — Broken Access Control

- [ ] Verificações de autorização em **cada** endpoint (não só no login)
- [ ] Usuário pode acessar recursos de outros usuários via IDOR? (ex: `?id=123` → trocar para `?id=124`)
- [ ] Diretórios com listagem habilitada (`Options -Indexes` no Apache)
- [ ] Arquivos sensíveis acessíveis diretamente via URL (`.env`, `config.php`, backups)
- [ ] Funções administrativas protegidas apenas por variável de sessão facilmente manipulável
- [ ] `is_admin` ou `role` vindo do `$_GET`/`$_POST` sem validação server-side
- [ ] Referência direta a arquivos via `include($_GET['page'])` (LFI/RFI)
- [ ] `exit`/`die` após header redirect? (sem exit, o código continua executando)

```php
// ❌ Errado
header("Location: /login.php");
// código continua executando aqui!

// ✅ Correto
header("Location: /login.php");
exit;
```

---

## A02:2021 — Cryptographic Failures

- [ ] Senhas hashadas com `password_hash()` (bcrypt/argon2)? Nunca MD5/SHA1
- [ ] Dados sensíveis trafegando via HTTP (sem HTTPS forçado)?
- [ ] Chaves, senhas, tokens hardcoded no código-fonte?
- [ ] Dados sensíveis logados (senhas em logs de erro, tokens em URL)?
- [ ] Uso de `rand()` ou `mt_rand()` para tokens? (usar `random_bytes()`)
- [ ] Cookies com flag `Secure` e `HttpOnly`?
- [ ] Algoritmos de criptografia obsoletos (DES, RC4, MD5 para integridade)?
- [ ] IV/nonce reutilizado em operações AES?

```php
// ❌ Errado
$hash = md5($password);
$token = md5(uniqid());

// ✅ Correto
$hash = password_hash($password, PASSWORD_ARGON2ID);
$token = bin2hex(random_bytes(32));
```

---

## A03:2021 — Injection

### SQL Injection
- [ ] Toda query usa PDO com prepared statements?
- [ ] Variáveis de usuário concatenadas diretamente em SQL?
- [ ] `ORDER BY`, `LIMIT`, colunas dinâmicas — tratados com whitelist?
- [ ] Funções depreciadas como `mysql_query()` ainda em uso?

```php
// ❌ Vulnerável
$sql = "SELECT * FROM users WHERE id = " . $_GET['id'];

// ✅ Seguro
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = :id");
$stmt->execute([':id' => (int)$_GET['id']]);
```

### Command Injection
- [ ] `exec()`, `shell_exec()`, `system()`, `passthru()`, `popen()` com input do usuário?
- [ ] `escapeshellarg()` e `escapeshellcmd()` aplicados quando inevitável?

### LDAP / XPath / Header Injection
- [ ] Input do usuário usado em queries LDAP sem sanitização?
- [ ] Input inserido em headers HTTP? (`header("Location: " . $_GET['url'])`)

---

## A04:2021 — Insecure Design

- [ ] Rate limiting em endpoints de login, registro, reset de senha?
- [ ] Mecanismo de bloqueio após N tentativas falhas?
- [ ] Tokens de reset de senha com expiração e uso único?
- [ ] Separação entre ambientes dev/prod (debug desabilitado em produção)?
- [ ] Validação de regras de negócio server-side (não só no frontend)?

---

## A05:2021 — Security Misconfiguration

- [ ] `display_errors = Off` em produção?
- [ ] `error_reporting` não expõe caminhos do servidor?
- [ ] `expose_php = Off` no `php.ini`?
- [ ] Versão do PHP/servidor exposta em headers?
- [ ] `allow_url_include = Off`?
- [ ] `open_basedir` configurado?
- [ ] Extensões PHP desnecessárias desabilitadas?
- [ ] phpMyAdmin, adminer expostos publicamente?
- [ ] `.htaccess` protegendo diretórios sensíveis?

```ini
; php.ini seguro para produção
display_errors = Off
log_errors = On
expose_php = Off
allow_url_include = Off
allow_url_fopen = Off
```

---

## A06:2021 — Vulnerable and Outdated Components

- [ ] `composer.json` com versões atualizadas? (`composer audit`)
- [ ] PHP em versão suportada com patches de segurança?
- [ ] Bibliotecas JavaScript (se houver) atualizadas?
- [ ] Verificar CVEs conhecidos para versões em uso

```bash
# Auditoria de dependências Composer
composer audit

# Verificar versões desatualizadas
composer outdated
```

---

## A07:2021 — Identification and Authentication Failures

- [ ] Senha mínima com política de complexidade?
- [ ] `session_regenerate_id(true)` após login bem-sucedido?
- [ ] `session_destroy()` completo no logout (inclusive cookie)?
- [ ] Timeout de sessão implementado?
- [ ] Proteção contra fixação de sessão?
- [ ] "Lembre-me" implementado de forma segura (token rotativo no banco)?
- [ ] MFA disponível para contas privilegiadas?
- [ ] Enumeration de usuários possível? (mensagens de erro diferentes para usuário/senha)

```php
// ❌ Errado — enumera usuários
if (!$user) echo "Usuário não encontrado";
if (!$validPass) echo "Senha incorreta";

// ✅ Correto
echo "Credenciais inválidas"; // mesma mensagem para os dois casos

// ✅ Regenerar sessão após login
session_start();
session_regenerate_id(true);
$_SESSION['user_id'] = $user['id'];
```

---

## A08:2021 — Software and Data Integrity Failures

- [ ] Deserialização de dados não confiáveis com `unserialize()`?
- [ ] Verificação de integridade em atualizações automáticas?
- [ ] Webhooks com verificação de assinatura (HMAC)?
- [ ] `json_decode()` com validação de schema?

```php
// ❌ Perigoso
$obj = unserialize($_COOKIE['data']);

// ✅ Use JSON quando possível
$data = json_decode($_COOKIE['data'], true);
// Ou use bibliotecas seguras de serialização
```

---

## A09:2021 — Security Logging and Monitoring Failures

- [ ] Tentativas de login falhas são logadas (com IP, timestamp)?
- [ ] Logs não contêm dados sensíveis (senhas, tokens, CPF)?
- [ ] Logs protegidos contra escrita pelo usuário web?
- [ ] Alertas para padrões suspeitos (brute force, múltiplos erros 500)?
- [ ] `error_log()` configurado para arquivo seguro?

---

## A10:2021 — Server-Side Request Forgery (SSRF)

- [ ] Código faz requisições HTTP baseadas em input do usuário?
- [ ] Whitelist de domínios/IPs permitidos?
- [ ] Bloqueio de IPs internos (127.0.0.1, 192.168.x.x, 169.254.x.x)?
- [ ] `curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS)` para restringir protocolo?

---

## EXTRAS — Frequentes em PHP

### XSS (Cross-Site Scripting)
- [ ] Todo output de variáveis usa `htmlspecialchars($var, ENT_QUOTES, 'UTF-8')`?
- [ ] Uso de `echo $_GET['q']` sem sanitização?
- [ ] Content-Type correto no header para evitar MIME sniffing?
- [ ] CSP (Content Security Policy) configurado?

```php
// ❌ Vulnerável
echo "Olá, " . $_GET['nome'];

// ✅ Seguro
echo "Olá, " . htmlspecialchars($_GET['nome'], ENT_QUOTES, 'UTF-8');
```

### CSRF
- [ ] Formulários com token CSRF único por sessão?
- [ ] Token verificado no server-side antes de processar?
- [ ] SameSite cookie attribute configurado?

```php
// Gerar token
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

// No formulário
echo '<input type="hidden" name="csrf_token" value="' . $_SESSION['csrf_token'] . '">';

// Verificar
if (!hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])) {
    http_response_code(403);
    die('CSRF token inválido');
}
```

### Upload de Arquivos
- [ ] Validação do tipo real do arquivo (não só extensão ou MIME do cliente)?
- [ ] Arquivo salvo fora do webroot ou com nome aleatório?
- [ ] Execução de PHP desabilitada no diretório de uploads?
- [ ] Tamanho máximo limitado?
- [ ] Scan de malware integrado (em ambientes críticos)?

```php
// ✅ Validação segura de imagem
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($_FILES['upload']['tmp_name']);
$allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

if (!in_array($mime, $allowed)) {
    die('Tipo de arquivo não permitido');
}

// Salvar com nome aleatório, sem extensão original
$filename = bin2hex(random_bytes(16)) . '.jpg';
move_uploaded_file($_FILES['upload']['tmp_name'], '/var/uploads/' . $filename);
```
