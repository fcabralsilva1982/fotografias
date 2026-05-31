# Headers HTTP de Segurança — Referência Completa

## Resumo Rápido — Headers Obrigatórios

| Header | Prioridade | O que previne |
|--------|-----------|---------------|
| `Content-Security-Policy` | 🔴 CRÍTICO | XSS, injeção de scripts |
| `Strict-Transport-Security` | 🔴 CRÍTICO | Downgrade para HTTP, MitM |
| `X-Content-Type-Options` | 🟠 ALTO | MIME sniffing |
| `X-Frame-Options` | 🟠 ALTO | Clickjacking |
| `Referrer-Policy` | 🟡 MÉDIO | Vazamento de dados em Referer |
| `Permissions-Policy` | 🟡 MÉDIO | Abuso de APIs do browser |
| `X-XSS-Protection` | 🔵 BAIXO | XSS (browsers legados) |

---

## Content-Security-Policy (CSP)

O header mais importante e mais complexo. Define de onde recursos podem ser carregados.

### CSP Restritivo (aplicações sem CDN externo)
```
Content-Security-Policy: 
  default-src 'self';
  script-src 'self';
  style-src 'self';
  img-src 'self' data:;
  font-src 'self';
  connect-src 'self';
  media-src 'none';
  object-src 'none';
  frame-ancestors 'none';
  base-uri 'self';
  form-action 'self';
  upgrade-insecure-requests;
```

### CSP com Bootstrap CDN + Google Fonts
```
Content-Security-Policy:
  default-src 'self';
  script-src 'self' https://cdn.jsdelivr.net https://cdn.jsdelivr.net;
  style-src 'self' https://cdn.jsdelivr.net https://fonts.googleapis.com;
  img-src 'self' data: https:;
  font-src 'self' https://fonts.gstatic.com;
  connect-src 'self';
  frame-ancestors 'none';
  base-uri 'self';
  form-action 'self';
```

### Modo Report-Only (para testar sem quebrar)
```
Content-Security-Policy-Report-Only:
  default-src 'self';
  report-uri /csp-report-endpoint;
```

> **Atenção:** `unsafe-inline` e `unsafe-eval` em `script-src` anulam a proteção contra XSS. Evitar sempre que possível. Se necessário, use nonces:
```php
$nonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: script-src 'nonce-{$nonce}' 'strict-dynamic'");
// Na tag script: <script nonce="<?= $nonce ?>">
```

---

## Strict-Transport-Security (HSTS)

Força HTTPS. **Só aplicar em produção com HTTPS funcionando.**

```
# Mínimo recomendado
Strict-Transport-Security: max-age=31536000

# Ideal (incluindo subdomínios)
Strict-Transport-Security: max-age=31536000; includeSubDomains

# Com preload (submeter em https://hstspreload.org)
Strict-Transport-Security: max-age=31536000; includeSubDomains; preload
```

> **Cuidado:** Uma vez enviado com `max-age` alto, o browser só aceita HTTPS por esse período. Não ativar sem certificado válido e renovação automática.

---

## X-Content-Type-Options

```
X-Content-Type-Options: nosniff
```
Impede o browser de "adivinhar" o Content-Type. Evita que um arquivo `.jpg` malicioso seja executado como JavaScript.

---

## X-Frame-Options

```
# Bloqueia completamente embedding em iframes
X-Frame-Options: DENY

# Permite apenas do mesmo domínio
X-Frame-Options: SAMEORIGIN
```

> Prefira o controle via CSP `frame-ancestors` que é mais flexível e moderno. Use `X-Frame-Options` como fallback para compatibilidade.

---

## Referrer-Policy

```
# Recomendado — envia referrer apenas em HTTPS para HTTPS do mesmo domínio
Referrer-Policy: strict-origin-when-cross-origin

# Mais restritivo — sem referrer nunca
Referrer-Policy: no-referrer

# Para APIs internas
Referrer-Policy: same-origin
```

---

## Permissions-Policy (Feature Policy)

```
# Bloquear todas as APIs sensíveis
Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()

# Permitir geolocalização apenas no próprio domínio
Permissions-Policy: geolocation=(self), camera=(), microphone=()
```

---

## Cache-Control para Páginas Autenticadas

```
Cache-Control: no-store, no-cache, must-revalidate, private
Pragma: no-cache
```
Evita que browsers e proxies cacheiem páginas com dados do usuário.

---

## Configuração no Apache (.htaccess)

```apache
<IfModule mod_headers.c>
    Header always set X-Content-Type-Options "nosniff"
    Header always set X-Frame-Options "DENY"
    Header always set X-XSS-Protection "1; mode=block"
    Header always set Referrer-Policy "strict-origin-when-cross-origin"
    Header always set Permissions-Policy "camera=(), microphone=(), geolocation=()"
    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"
    Header always set Content-Security-Policy "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none';"
    Header always unset X-Powered-By
    Header always unset Server
</IfModule>
```

---

## Configuração no Nginx

```nginx
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "DENY" always;
add_header X-XSS-Protection "1; mode=block" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;
add_header Permissions-Policy "camera=(), microphone=(), geolocation=()" always;
add_header Strict-Transport-Security "max-age=31536000; includeSubDomains; preload" always;
add_header Content-Security-Policy "default-src 'self'; script-src 'self'; frame-ancestors 'none';" always;
server_tokens off;
```

---

## Verificação Rápida

Ferramentas para testar os headers da sua aplicação:

- **securityheaders.com** — Análise e nota de A+ a F
- **observatory.mozilla.org** — Mozilla Observatory
- **curl** local:
```bash
curl -I https://seusite.com.br | grep -i "security\|content\|frame\|strict\|referrer\|permission"
```
