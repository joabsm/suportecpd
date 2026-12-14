# Rainha dos Personalizados (PHP + MySQL + Bootstrap 5)

Requisitos: PHP 8.0+ (extensão PDO MySQL) e MySQL/MariaDB.

## Instalação nova
1. Crie o banco e importe a estrutura:
   `mysql -u root -p -e "CREATE DATABASE rainha_personalizados CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"`
   `mysql -u root -p rainha_personalizados < schema.sql`
2. Ajuste usuário e senha do MySQL em `config.php`
3. Rode localmente: `php -S localhost:8000` dentro desta pasta e abra http://localhost:8000
4. No primeiro acesso a tela de login pede para criar a conta. Faça isso logo após instalar.

## Hospedagem grátis (InfinityFree)
1. No painel da hospedagem, crie um banco em **MySQL Databases** e anote servidor (ex.: `sql123.infinityfree.com`), usuário, nome do banco e senha.
2. No **phpMyAdmin**, abra o banco criado, vá em **Importar** e envie o `schema.sql`.
3. Envie todos os arquivos desta pasta para a pasta `htdocs` (FTP ou Gerenciador de arquivos). Copie `config.exemplo.php` para `config.php` e coloque os dados do passo 1 (o `host` é o servidor do banco, não `localhost`).
4. Ative o SSL gratuito no painel e acesse por `https://`. No primeiro acesso, crie a conta em `login.php`.
5. A **loja do cliente** fica em `/loja.php` (entrega/frete, promoções e cupons se configuram em **Minha loja**; avisos push exigem HTTPS e as extensões `openssl` e `curl` do PHP; o **Pix automático** e o **cartão (Checkout Pro)** do Mercado Pago se ligam em **Minha loja → Pagamento** e exigem que a hospedagem permita conexões HTTPS de saída e `curl` (funcionam no InfinityFree: o sistema confere os pagamentos sozinho, sem webhook); lá também ficam o **controle de taxas** (resumo do mês, líquido e dinheiro a liberar) e o acréscimo opcional no cartão; a **Minha loja** é organizada em abas, e a aba **Contas** liga/desliga o login opcional dos clientes e cria “Nova senha” para quem esqueceu; o comprovante de pagamento é gerado pelo sistema em `comprovante.php`; o banco se atualiza sozinho ao subir os arquivos por FTP). Ela só abre depois que você ligar em **Minha loja → Loja ligada** (e publicar os produtos).
6. Limites da hospedagem grátis: arquivos PHP/JS de até 1 MB e demais arquivos de até 10 MB (o sistema respeita isso); envio de imagens pelo site até 20 MB. A tela Atualizações pode não conseguir acessar o GitHub: se falhar, baixe o pacote da release e envie os arquivos por cima (o `config.php` e a pasta `uploads` não são tocados).

## Atualizando da versão anterior (sem login)
Rode `mysql -u root -p < migracao_v2.sql` e depois substitua os arquivos.

## Atualizando da versão com login (v2)
Rode `mysql -u root -p < migracao_v3.sql` (cria a tabela de despesas) e substitua os arquivos.

## Backup
- Configurações → **Backup**: backup completo (dados + fotos e artes da pasta `uploads`) em partes .zip de até 8 MB, ou só os dados (.sql).
- **Restaurar**: envie o .sql ou as partes .zip (uma por vez no InfinityFree, começando pela parte 1). Antes de trocar os dados, o sistema guarda uma cópia em `backups/`.
- Mudar de servidor: baixe todas as partes no sistema antigo e restaure no novo. Usuário e senha vêm junto com os dados.
- Automático (cron, todo dia às 2h): `0 2 * * * php /caminho/rainha-php/backup_cli.php`
- Restaurar: `mysql -u usuario -p rainha_personalizados < arquivo.sql`

## Segurança
- O `.htaccess` bloqueia .sql/.md e as pastas `includes` e `backups` (Apache). No Nginx, bloqueie esses caminhos na configuração.
- Use HTTPS em produção.
