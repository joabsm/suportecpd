# Atualizações pelo GitHub (repositório joabsm/suportecpd)

O projeto fica na pasta `rainha-php/` do repositório. Cada versão vira uma **Release** com o arquivo `rainha-vX.Y.Z.zip`, e o sistema do cliente lê a última Release.

## Como uma atualização sai (automático)
1. Claude altera o código e envia para a branch `main`, aumentando o número em `rainha-php/VERSION` (ex.: `1.0.1`).
2. O GitHub Actions (`.github/workflows/release.yml`) detecta a mudança no `VERSION`, confere a sintaxe de todos os PHP, gera o zip e publica a Release `v1.0.1`.
3. No cliente: **Atualizações → Verificar atualização → Atualizar**.

Mudou só código sem aumentar o `VERSION`? Fica no GitHub, mas não vira Release (o cliente não vê).
Para publicar na mão: GitHub → Actions → "Release Rainha" → Run workflow.

## Primeira instalação no cliente (última vez com acesso remoto)
1. Baixe https://github.com/joabsm/suportecpd/releases/download/v1.0.0/rainha-v1.0.0.zip
2. Extraia **por cima** da pasta do sistema no cliente. `config.php`, `uploads/` e `backups/` não estão no zip, então nada se perde. Pode apagar `reparar_banco.php`, `migracao_v2.sql` e `migracao_v3.sql` (o pacote já faz isso).
3. Abra **Atualizações** e confira os "Requisitos deste computador". Se o cURL reclamar de certificado, a própria tela diz o ajuste no `php.ini`.
4. Teste antes numa cópia do sistema, com a release 1.0.0 e depois a 1.0.1.

## O que o sistema faz sozinho ao atualizar
1. Confere: zip seguro, SHA-256 de cada arquivo, sintaxe de todo PHP e (se ativada) a assinatura. Qualquer falha → **nada é alterado**.
2. Backup do banco (`.sql`) e dos arquivos (`.zip`) em `backups/atualizacao/` (guarda os 5 últimos).
3. Copia os arquivos, remove os que saíram do projeto e roda as migrações (`includes/migracoes.php`).
4. Se der erro na cópia ou nas migrações, **devolve os arquivos** para a versão anterior sozinho.
5. Nunca toca em `config.php`, `uploads/` e `backups/`.

"Voltar para uma versão anterior" restaura só os arquivos (os dados atuais continuam). O `.sql` serve para restaurar o banco pelo phpMyAdmin, se precisar.
Sem internet no cliente: envie o zip e use "Enviar pacote manualmente".

## Assinatura dos pacotes (desligada por enquanto)
Hoje os pacotes saem **sem assinatura**: a segurança vem do HTTPS do GitHub e das conferências acima. Para ligar (protege o cliente se alguém invadir sua conta do GitHub):
1. No seu PC, com `extension=sodium` ativo: `C:\xampp\php\php.exe empacotar.php gerar-chaves` (na pasta `rainha-php`).
2. Guarde o `chave_privada.txt` em lugar seguro e cadastre o conteúdo como segredo `CHAVE_PRIVADA` em GitHub → Settings → Secrets and variables → Actions.
3. Suba o `includes/chave_publica.txt` no repositório. A partir da Release seguinte o cliente passa a exigir assinatura.

## Limites
- A API do GitHub permite 60 consultas/hora por IP, mais que suficiente para o botão.
- O repositório é público: nunca coloque senhas ou chaves em arquivos do projeto (o `config.php` fica de fora de propósito, via `.gitignore`).
- Qualquer usuário logado consegue abrir a tela de atualizações.
- Tags do repositório (`vX.Y.Z`) são usadas só pelo Rainha. Se usar o repositório para outro projeto, ele precisa ter outro padrão de tag.
