# Rainha dos Personalizados (PHP + MySQL + Bootstrap 5)

Requisitos: PHP 8.0+ (extensão PDO MySQL) e MySQL/MariaDB.

## Instalação nova
1. Importe o banco: `mysql -u root -p < schema.sql`
2. Ajuste usuário e senha do MySQL em `config.php`
3. Rode localmente: `php -S localhost:8000` dentro desta pasta e abra http://localhost:8000
4. No primeiro acesso a tela de login pede para criar a conta. Faça isso logo após instalar.

## Atualizando da versão anterior (sem login)
Rode `mysql -u root -p < migracao_v2.sql` e depois substitua os arquivos.

## Atualizando da versão com login (v2)
Rode `mysql -u root -p < migracao_v3.sql` (cria a tabela de despesas) e substitua os arquivos.

## Backup
- Menu **Backup**: baixar cópia completa ou salvar no servidor.
- Automático (cron, todo dia às 2h): `0 2 * * * php /caminho/rainha-php/backup_cli.php`
- Restaurar: `mysql -u usuario -p rainha_personalizados < arquivo.sql`

## Segurança
- O `.htaccess` bloqueia .sql/.md e as pastas `includes` e `backups` (Apache). No Nginx, bloqueie esses caminhos na configuração.
- Use HTTPS em produção.
