# Copilot Instructions - Sistema Fotografias

## Visao geral do projeto

Aplicacao web em PHP procedural para detectar imagens semelhantes com dHash + distancia de Hamming.
A interface e de pagina unica e concentra analise, filtro, ordenacao, visualizacao e exclusao seletiva.

Arquivos principais:
- index.php: entrada principal, processa analise e exclusao, renderiza interface.
- funcoes.php: funcoes de hash, comparacao e metadados.
- exibir.php: entrega imagens permitidas da sessao atual.
- processar.php e resultado.php: compatibilidade, redirecionam para index.php.

## Tecnologias utilizadas

#### Backend
- PHP 8.1+
- Extensao GD para processamento de imagem
- Sessao nativa do PHP

#### Frontend
- HTML5
- CSS3 + Bootstrap 5
- JavaScript vanilla

#### Testes
- Validacao manual em navegador
- Verificacao de erros de sintaxe e analise estatica basica no editor

## Resources
Podem ser scripts para agilizar validacoes, testes manuais guiados e padroes de estrutura para funcoes utilitarias.

---

## Estilo de codigo geral

- Comentarios apenas quando a intencao nao for obvia.
- Prefira alteracoes pequenas e objetivas.
- Mantenha consistencia de nomenclatura em portugues para variaveis de dominio.
- Sempre validar entradas antes de processar.
- Sempre escapar saidas HTML com htmlspecialchars em contexto de interface.
- Pode editar mais de um arquivo quando a mudanca exigir consistencia de fluxo.

---
applyTo: "**/*.{html,css,htm}"
---

# Instrucoes HTML/CSS - Sistema Fotografias

## Requisitos HTML

- Usar marcacao semantica e acessivel.
- Sempre incluir html com lang pt-BR.
- Sempre incluir meta viewport.
- Formularios com label associado aos campos.
- Inputs com atributos de validacao nativa (required, min, max, etc.) quando aplicavel.
- Em imagens de preview, usar alt descritivo simples.

## Requisitos CSS

- Manter layout responsivo para desktop e mobile.
- Preservar o visual de pagina unica (painel de analise + painel de resultados).
- Evitar CSS excessivamente complexo para componentes simples.
- Preferir classes reutilizaveis e nomes claros.
- Incluir feedback visual de estado (ex.: destaque de card, loading, botoes desabilitados).

---
applyTo: "**/*.{js,mjs,ts}"
---

# Instrucoes JavaScript - Sistema Fotografias

## Requisitos JavaScript

- Usar JavaScript moderno compativel com navegadores atuais.
- Nao usar jQuery.
- Priorizar funcoes pequenas para interacoes de UI.
- Tratar valores invalidos de input (filtro/ordenacao) antes de aplicar.
- Evitar logica de negocio critica apenas no cliente; manter validacao no servidor.

## Interacoes obrigatorias da UI atual

- Selecao em massa das imagens similares.
- Filtro por distancia em tempo real.
- Ordenacao dos cards (distancia, tamanho e data).
- Indicador visual de progresso de analise no submit.

---
applyTo: "**/*.php"
---

# Instrucoes PHP - Sistema Fotografias (Estruturado Procedural)

## Perfil do projeto

- PHP procedural (sem framework MVC).
- Sem banco de dados na versao atual.
- Sessao como mecanismo de estado da analise atual.

## Arquitetura esperada

- index.php concentra fluxo principal:
  - acao analisar: varrer diretorio, calcular hashes, montar grupos.
  - acao excluir: remover apenas imagens similares selecionadas e permitidas.
  - renderizar interface unica.
- funcoes.php concentra utilitarios puros e reaproveitaveis.
- exibir.php apenas entrega imagens autorizadas na sessao.

## Regras funcionais do dominio

- Imagem original do grupo nao deve ser excluida.
- Exclusao permitida apenas para caminhos de imagens similares presentes na sessao atual.
- Filtro e ordenacao devem ser preservados ao excluir (persistencia em sessao).
- Distancia de comparacao baseia-se em Hamming sobre dHash de 64 bits.

## Seguranca obrigatoria

### Entrada de dados

- Validar e normalizar todo GET e POST.
- Diretorio informado pelo usuario deve ser validado com is_dir antes da analise.
- Threshold deve ser convertido para inteiro e limitado a faixa permitida.

### Saida e renderizacao

- Escapar toda saida dinamica com htmlspecialchars(ENT_QUOTES, UTF-8).
- Nunca imprimir caminho de arquivo sem escape.

### Sessao

- Iniciar sessao no topo dos endpoints que dependem de estado.
- Usar apenas chaves de sessao necessarias e com nomes claros.
- Limpar mensagens flash apos leitura.

### Endpoint de imagem

- exibir.php deve rejeitar qualquer caminho que nao esteja na lista permitida da sessao.
- Validar existencia do arquivo antes de readfile.
- Definir Content-Type com base no getimagesize quando valido.

### POST que altera estado

- Toda operacao destrutiva deve usar POST.
- Confirmacao no cliente e validacao no servidor.
- Recomendacao de evolucao: adicionar token CSRF para analisar e excluir.

## Qualidade e manutencao

- Evitar suprimir erros com operador @ em novos codigos.
- Evitar duplicacao de logica entre index.php e funcoes.php.
- Preferir comparacoes estritas com terceiro parametro true quando aplicavel.
- Encerrar requisicoes com exit apos header Location.

## Performance

- A comparacao atual e O(n^2); para diretorios grandes, considerar limite de imagens por analise.
- Quando houver muitos arquivos, apresentar mensagem orientando analise em lotes.

## O que nao gerar

- eval, exec, system ou passthru com dados de usuario.
- Exclusao de arquivo com caminho vindo direto de input sem whitelist da sessao.
- Redirecionamento para URL externa sem validacao.
- Mensagens de erro tecnicas expostas ao usuario final.

## Checklist do projeto atual

- [ ] Fluxo principal funcionando em pagina unica.
- [ ] Analise e exclusao no mesmo arquivo de entrada (index.php).
- [ ] Imagens originais preservadas na exclusao.
- [ ] Exclusao restrita a imagens similares da sessao.
- [ ] Filtro e ordenacao persistidos na sessao apos exclusao.
- [ ] Saidas HTML escapadas.
- [ ] Endpoints com validacao de entrada.
- [ ] exibir.php protegido contra acesso fora da sessao.
- [ ] Interface responsiva e utilizavel em mobile e desktop.
