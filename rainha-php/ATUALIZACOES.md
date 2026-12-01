# Atualizações pelo GitHub — passo a passo

## O que cada arquivo faz e onde fica

| Arquivo | Pasta | Vai para o cliente? |
|---|---|---|
| `atualizar.php` | raiz do sistema | sim (é a tela "Atualizações") |
| `includes/migracoes.php` | `includes/` | sim (substitui o `reparar_banco.php`) |
| `includes/layout.php` | `includes/` | sim (novo item de menu + versão) |
| `VERSION` | raiz | sim |
| `config.exemplo.php` | raiz | sim (modelo; o `config.php` real nunca é tocado) |
| `htaccess.txt` → renomear para `.htaccess` | raiz | sim |
| `gitignore.txt` → renomear para `.gitignore` | raiz | não (só GitHub) |
| `empacotar.php` | raiz **do seu PC** | não (nunca vai no pacote) |
| `ATUALIZACOES.md` | raiz | não |

`reparar_banco.php`, `migracao_v2.sql` e `migracao_v3.sql` deixam de ser necessários (o pacote apaga no cliente).

## Preparação (uma vez só)

1. **Seu PC**: coloque os arquivos acima na pasta do sistema. Renomeie `htaccess.txt` → `.htaccess` e `gitignore.txt` → `.gitignore`. Se já existir um `.htaccess`, compare e mantenha o mais completo.
2. **Chaves de assinatura** (protege o cliente caso alguém invada sua conta do GitHub). No `php.ini` do XAMPP deixe `extension=sodium` ativo e rode, na pasta do sistema:
   `C:\xampp\php\php.exe empacotar.php gerar-chaves`
   - `chave_privada.txt`: **faça cópia em lugar seguro** e nunca suba no GitHub (o `.gitignore` já bloqueia).
   - `includes/chave_publica.txt`: vai dentro do sistema. Se perder a privada, só recuperando com acesso remoto ao cliente.
3. **GitHub**: crie o repositório **público** (ex.: `rainha-personalizados`). Na pasta do sistema:
   `git init`, `git add .`, `git commit -m "v1.0.0"`, `git branch -M main`, `git remote add origin https://github.com/USUARIO/rainha-personalizados.git`, `git push -u origin main`
   (confira antes que `config.php` e `chave_privada.txt` não aparecem em `git status`).
4. Em `atualizar.php`, linha `const REPO_PADRAO = '...'`, troque por `'USUARIO/rainha-personalizados'` (ou preencha depois na própria tela).
5. Gere o primeiro pacote: `C:\xampp\php\php.exe empacotar.php 1.0.0` → sai `dist\rainha-v1.0.0.zip`.
6. No GitHub: **Releases → Draft a new release** → tag `v1.0.0` → anexe o `rainha-v1.0.0.zip` (arrastando) → **Publish release**.
7. **No cliente (última vez com acesso remoto)**: extraia o `rainha-v1.0.0.zip` por cima da pasta do sistema (o `config.php`, `uploads/` e `backups/` não estão no zip, então nada é perdido). Abra **Atualizações** e confira os "Requisitos deste computador" (tudo ✔; se aparecer ✖ no cURL/certificado, a própria tela diz o que ajustar no `php.ini`).

## Rotina de cada atualização

1. Altere o código normalmente.
2. Se precisar de mudança no banco, adicione uma entrada em `lista_migracoes()` no `includes/migracoes.php` (há um exemplo comentado). Ela roda uma única vez no cliente.
3. `C:\xampp\php\php.exe empacotar.php 1.0.1` (confere a sintaxe de todos os arquivos, gera e assina o zip).
4. `git add . && git commit -m "v1.0.1" && git push`
5. GitHub → nova Release com tag `v1.0.1` + anexar `dist\rainha-v1.0.1.zip` + escrever as novidades (aparecem na tela do cliente).
6. Avise o cliente: **Atualizações → Verificar atualização → Atualizar**.

Sem internet no cliente? Mande o `rainha-vX.Y.Z.zip` e ele usa "Enviar pacote manualmente" (mesmas conferências).

## O que o sistema faz sozinho ao atualizar

1. Confere: zip seguro, assinatura, SHA-256 de cada arquivo e sintaxe de todo PHP. Qualquer falha → **nada é alterado**.
2. Backup do banco (`.sql`) e dos arquivos (`.zip`) em `backups/atualizacao/` (guarda os 5 últimos).
3. Copia os arquivos, remove os que saíram do projeto e roda as migrações.
4. Se der erro na cópia ou nas migrações, **devolve os arquivos** para a versão anterior automaticamente.
5. Nunca toca em `config.php`, `uploads/` e `backups/`.

"Voltar para uma versão anterior" restaura só os arquivos (os dados atuais continuam). O `.sql` serve para restaurar o banco manualmente pelo phpMyAdmin, se algum dia precisar.

## Limites
- A API do GitHub permite 60 consultas/hora por IP, mais que suficiente para o botão.
- O repositório é público: nunca coloque senhas ou chaves dentro dos arquivos (o `config.php` fica de fora de propósito).
- Qualquer usuário logado no sistema consegue abrir a tela de atualizações.
