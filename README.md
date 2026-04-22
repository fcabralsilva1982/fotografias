# Sistema Fotografias

[![Licenca: GPL v3](https://img.shields.io/badge/Licen%C3%A7a-GPLv3-blue.svg)](https://www.gnu.org/licenses/gpl-3.0)

Aplicacao web em PHP para localizar imagens semelhantes usando dHash e distancia de Hamming, com interface unica para comparar, filtrar, visualizar e compactar imagens.

## Visao geral

O sistema foi desenvolvido para uso local em ambiente PHP com extensao GD habilitada. Ele permite:

- comparar imagens semelhantes dentro de uma pasta
- exibir progresso da analise em tempo real
- visualizar miniaturas e ampliar imagens encontradas
- escolher qual imagem preservar no grupo com base em maior resolucao e data mais antiga
- compactar imagens gerando novos arquivos com sufixo `_compress`
- selecionar pasta por um navegador interno de diretorios

## Funcionalidades atuais

### Comparar

- analisa apenas a pasta informada, sem subpastas
- compara imagens por perceptual hash dHash
- usa distancia de Hamming para definir similaridade
- permite ajustar sensibilidade de `0` a `10`
- mostra progresso em tempo real durante a leitura e comparacao
- permite filtrar, ordenar e excluir imagens similares

### Compactar

- gera um novo arquivo na mesma pasta da imagem original
- nao sobrescreve a imagem original
- permite escolher nivel de compactacao: `leve`, `medio` ou `alto`
- mostra progresso em tempo real durante a compactacao
- grava o arquivo final com sufixo `_compress`

Exemplos:

- `foto.jpg` -> `foto_compress.jpg`
- `DSCF3311.JPG` -> `DSCF3311_20-04-2026_compress.JPG` quando o nome original nao contiver data

### Regras de preservacao da imagem original

Quando o sistema identifica um grupo de imagens semelhantes, a imagem marcada como original preservada e escolhida por esta ordem:

1. maior resolucao
2. data mais antiga
3. maior tamanho em bytes
4. caminho do arquivo como desempate final

## Formatos suportados

Atualmente o sistema compara e compacta estes formatos:

- JPG
- JPEG
- PNG
- WEBP
- GIF
- BMP

## Estrutura do projeto

- `index.php`: fluxo principal, interface, comparacao, compactacao, exclusao e respostas JSON em lotes
- `funcoes.php`: utilitarios de hash, imagem, cache e compactacao
- `exibir.php`: entrega imagens permitidas pela sessao
- `processar.php`: compatibilidade com fluxo anterior
- `resultado.php`: compatibilidade com fluxo anterior
- `.user.ini`: configuracoes locais para streaming em ambientes FastCGI

## Requisitos

- PHP 8.1 ou superior
- extensao GD habilitada
- Apache ou ambiente equivalente com suporte a PHP
- sessoes habilitadas
- permissao de leitura na pasta das imagens
- permissao de escrita na pasta das imagens para gerar arquivos `_compress`

## Ambiente recomendado

O projeto foi usado e ajustado em ambiente Windows com Laragon. Tambem pode funcionar em outros ambientes PHP equivalentes.

## Endurecimento para producao

Este projeto nasceu para uso local. Antes de publicar em um servidor acessivel por terceiros, habilite pelo menos estas protecoes:

- HTTPS obrigatorio no servidor web
- autenticacao de acesso com as variaveis `APP_ADMIN_USER` e `APP_ADMIN_PASSWORD_HASH`
- restricao das pastas permitidas com `APP_ALLOWED_BASE_DIRS`
- permissoes do sistema operacional para que o usuario do PHP so leia e grave onde realmente precisa
- logs do servidor e rotacao de sessoes

Exemplo de configuracao de ambiente:

```text
APP_ADMIN_USER=admin
APP_ADMIN_PASSWORD_HASH=$2y$10$coloque_aqui_um_hash_gerado_com_password_hash
APP_ALLOWED_BASE_DIRS=C:\imagens\clientes;D:\acervo_publicado
```

Observacoes:

- se `APP_ADMIN_PASSWORD_HASH` estiver vazio, a aplicacao fica sem login
- se `APP_ALLOWED_BASE_DIRS` estiver vazio, a aplicacao aceita qualquer pasta acessivel pelo PHP
- em producao, trate ambas as configuracoes como obrigatorias

### Configuracao importante para progresso em tempo real

Se o ambiente usar FastCGI e o progresso em tempo real nao aparecer corretamente, verifique o arquivo `.user.ini` na raiz do projeto:

```ini
output_buffering = Off
implicit_flush = On
zlib.output_compression = Off
```

Em alguns ambientes pode ser necessario reiniciar o Apache ou o PHP-FPM/FastCGI depois dessa alteracao.

## Como instalar

### Opcao 1: Laragon

1. Copie a pasta do projeto para dentro de `C:\laragon\www\fotografias`
2. Inicie o Laragon
3. Ative Apache e PHP
4. Acesse no navegador:

```text
http://localhost/fotografias/
```

### Opcao 2: Servidor Apache/PHP local

1. Publique a pasta do projeto em um diretorio servido pelo Apache
2. Garanta que a extensao GD esteja ativa no `php.ini`
3. Garanta que sessoes estejam funcionando
4. Acesse a URL correspondente no navegador

## Como usar

### Comparar imagens

1. Abra a aba `Comparar`
2. Escolha a pasta com `Selecionar pasta` ou digite o caminho manualmente
3. Ajuste a sensibilidade
4. Clique em `Analisar`
5. Aguarde o progresso em tempo real
6. Revise os grupos encontrados
7. Exclua apenas as imagens similares desejadas

### Compactar imagens

1. Abra a aba `Compactar`
2. Escolha a pasta com `Selecionar pasta` ou digite o caminho manualmente
3. Selecione o nivel de compactacao
4. Clique em `Compactar`
5. Aguarde a barra de progresso
6. Verifique os arquivos gerados com sufixo `_compress`

## Niveis de compactacao

- `Leve`: menor agressividade, maior qualidade visual
- `Medio`: equilibrio entre qualidade e reducao
- `Alto`: mais agressivo, maior chance de reduzir tamanho

Observacao: o arquivo `_compress` pode ser salvo mesmo quando nao houver ganho de tamanho, para permitir comparacao manual do resultado.

## Cache de hashes

Para acelerar novas analises, o sistema grava um cache local de hashes no diretorio temporario do PHP.

Isso reduz o custo de reprocessar imagens que nao mudaram entre uma execucao e outra.

## Limitacoes atuais

- a comparacao considera apenas a pasta informada, sem subpastas
- o projeto nao usa banco de dados
- a comparacao ainda depende de processamento em CPU
- a aba `Config` e a aba `Renomear` existem na interface, mas ainda sao reservadas para evolucoes futuras

## Seguranca e comportamento

- a interface usa token CSRF nos formularios
- a exibicao de imagens em `exibir.php` depende de autorizacao via sessao
- a exclusao atua apenas sobre imagens similares presentes na sessao atual
- a imagem original do grupo nao entra como candidata a exclusao
- cookies de sessao usam `HttpOnly`, `SameSite=Lax` e `Secure` quando a aplicacao esta em HTTPS
- a aplicacao envia cabecalhos de seguranca HTTP e pode limitar acesso por login e por diretorios-base permitidos

## Dicas de uso

- prefira analisar lotes de imagens da mesma camera ou do mesmo evento
- use a compactacao em uma copia da pasta na primeira execucao, se quiser validar visualmente o resultado
- revise os grupos antes de excluir arquivos

## Solucao de problemas

### O progresso nao aparece em tempo real

- confirme que `.user.ini` esta ativo
- reinicie o servidor web
- verifique se `output_buffering` e `zlib.output_compression` estao desativados

### Nenhuma imagem foi encontrada

- confirme que a pasta informada existe
- confirme que ha arquivos com extensoes suportadas
- confirme que a pasta nao esta vazia

### A compactacao nao gera arquivos

- confirme permissao de escrita na pasta
- confirme que a extensao GD suporta o formato da imagem
- confirme que a pasta informada contem arquivos suportados

## Licenca

Este projeto esta licenciado sob a GNU General Public License v3.0 (GPL v3).

Copyright (C) 2026 fcabralsilva1982.

Consulte o arquivo LICENSE para o texto completo da licenca.

Resumo pratico:

- voce pode usar, estudar e modificar o projeto
- voce pode redistribuir o projeto
- trabalhos derivados redistribuidos devem permanecer sob GPL v3
- o codigo e fornecido sem garantia

Mais informacoes:

- <https://www.gnu.org/licenses/gpl-3.0.html>

## Publicacao no GitHub

Ao publicar o projeto, mantenha o arquivo LICENSE na raiz do repositorio para que a licenca seja identificada corretamente pelo GitHub.
