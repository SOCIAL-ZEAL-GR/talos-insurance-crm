"""Runs only inside the disposable integration-suite database."""
import json
import secrets
import subprocess
import zipfile


def run_checks(PHP, APP, TMP, env, sql, run, mysql, ids, check):
    tool = APP / 'bin/portfolio-transfer.php'
    snapshot = TMP / 'portfolio.zip'
    source_config = APP / 'config/local.php'
    public_export = subprocess.run([PHP, str(tool), 'export', str(source_config), ids['A']['office'], str(APP / 'public' / 'unsafe.zip')], env=env, capture_output=True)
    check('portfolio refuses exporting personal records into public', public_export.returncode != 0 and not (APP / 'public' / 'unsafe.zip').exists())
    old_policy = secrets.token_hex(16)
    coverage = secrets.token_hex(16)
    sql("INSERT INTO policies(id,office_id,customer_id,number,title,expires_on,gross_cents,created_at,updated_at) VALUES ('"+old_policy+"','"+ids['A']['office']+"','"+ids['A']['customer']+"','HIST-2025','Historical','2025-02-12',NULL,NOW(),NOW())")
    sql("INSERT INTO coverages(id,policy_id,label,sum_cents,deductible) VALUES ('"+coverage+"','"+old_policy+"','Historical cover',12345678901234,'100 EUR')")
    before = sql('SELECT COUNT(*) FROM customers')
    config_bytes = source_config.read_bytes()
    run([PHP, str(tool), 'export', str(source_config), ids['A']['office'], str(snapshot)])
    check('portfolio export leaves source and configuration unchanged', sql('SELECT COUNT(*) FROM customers') == before and source_config.read_bytes() == config_bytes)
    with zipfile.ZipFile(snapshot) as archive:
        portfolio = json.loads(archive.read('portfolio.json'))
    check('portfolio export isolates the selected office', portfolio['counts'] == {'customers': 1, 'policies': 2, 'coverages': 1} and all(c['office_id'] == ids['A']['office'] for c in portfolio['tables']['customers']))
    check('portfolio excludes accounts SMTP and credentials', set(portfolio['tables']) == {'customers', 'policies', 'coverages'} and 'db_password' not in json.dumps(portfolio))
    run(mysql + ['-e', 'CREATE DATABASE talos_copy CHARACTER SET utf8mb4;'])
    statements = []
    for table in sql('SHOW TABLES').splitlines():
        raw = run(mysql + ['talos_test', '-e', 'SHOW CREATE TABLE `' + table + '`']).stdout
        statements.append(raw.split('\t', 1)[1].replace('\\n', '\n').strip())
    run(mysql + ['talos_copy', '-e', 'SET FOREIGN_KEY_CHECKS=0;' + ';'.join(statements) + ';'])
    target_office = secrets.token_hex(16)
    run(mysql + ['talos_copy', '-e', "INSERT INTO offices(id,name,email,created_at) VALUES ('" + target_office + "','Copy target','target@example.test',NOW()); INSERT INTO roles SELECT * FROM talos_test.roles WHERE office_id IS NULL; INSERT INTO users SELECT * FROM talos_test.users WHERE kind='platform'; INSERT INTO settings(scope_id,name,value) VALUES ('platform','transfer_sentinel','keep-me');"])
    target_config = TMP / 'copy-config.php'
    env['TALOS_TRANSFER_SOURCE'] = str(source_config)
    env['TALOS_TRANSFER_TARGET'] = str(target_config)
    run([PHP, '-r', "$c=require getenv('TALOS_TRANSFER_SOURCE');$c['dsn']=str_replace('dbname=talos_test','dbname=talos_copy',$c['dsn']);$c['environment']='staging';$c['installation_id']=bin2hex(random_bytes(16));file_put_contents(getenv('TALOS_TRANSFER_TARGET'),'<?php return '.var_export($c,true).';');"])
    target_bytes = target_config.read_bytes()

    def target_sql(query):
        return run(mysql + ['talos_copy', '-e', query]).stdout.strip()

    target_sql('ALTER TABLE policies MODIFY COLUMN gross_cents BIGINT NOT NULL')
    old_schema = subprocess.run([PHP, str(tool), 'import', str(target_config), target_office, str(snapshot)], env=env, capture_output=True)
    check('portfolio preview catches required-premium schema before applying', old_schema.returncode != 0 and b'policies.gross_cents' in old_schema.stderr and target_sql('SELECT COUNT(*) FROM customers') == '0')
    target_sql('ALTER TABLE policies MODIFY COLUMN gross_cents BIGINT NULL')
    preview = json.loads(run([PHP, str(tool), 'import', str(target_config), target_office, str(snapshot)]).stdout)
    check('portfolio preview never writes', preview['status'] == 'preview_only' and target_sql('SELECT COUNT(*) FROM customers') == '0')
    applied = json.loads(run([PHP, str(tool), 'import', str(target_config), target_office, str(snapshot), 'apply']).stdout)
    check('portfolio copy applies into the requested staging office', applied['status'] == 'applied' and target_sql("SELECT COUNT(*) FROM customers WHERE office_id='" + target_office + "'") == '1')
    check('portfolio preserves all periods including expired policies', target_sql("SELECT COUNT(*) FROM policies WHERE expires_on='2025-02-12'") == '1')
    check('portfolio remaps customer and policy foreign keys', target_sql('SELECT COUNT(*) FROM policies p JOIN customers c ON c.id=p.customer_id AND c.office_id=p.office_id') == '2')
    check('portfolio preserves exact amounts and coverage relations', target_sql('SELECT SUM(gross_cents) FROM policies') == '24000' and target_sql('SELECT v.sum_cents FROM coverages v JOIN policies p ON p.id=v.policy_id') == '12345678901234')
    check('portfolio preserves unknown premiums as NULL rather than zero', target_sql('SELECT COUNT(*) FROM policies WHERE gross_cents IS NULL') == '1' and target_sql('SELECT COUNT(*) FROM policies WHERE gross_cents=0') == '0')
    check('portfolio leaves target admin settings and configuration intact', target_sql('SELECT COUNT(*) FROM users') == '1' and target_sql("SELECT value FROM settings WHERE name='transfer_sentinel'") == 'keep-me' and target_config.read_bytes() == target_bytes)
    duplicate = subprocess.run([PHP, str(tool), 'import', str(target_config), target_office, str(snapshot), 'apply'], env=env, capture_output=True)
    check('portfolio refuses a populated target without partial writes', duplicate.returncode != 0 and target_sql('SELECT COUNT(*) FROM policies') == '2')
    same = subprocess.run([PHP, str(tool), 'import', str(source_config), ids['A']['office'], str(snapshot), 'apply'], env=env, capture_output=True)
    check('portfolio rejects the source installation as target', same.returncode != 0)
    run([PHP, '-r', "$c=require getenv('TALOS_TRANSFER_TARGET');$c['environment']='production';file_put_contents(getenv('TALOS_TRANSFER_TARGET'),'<?php return '.var_export($c,true).';');"])
    prod = subprocess.run([PHP, str(tool), 'import', str(target_config), target_office, str(snapshot), 'apply'], env=env, capture_output=True)
    check('portfolio refuses a production target', prod.returncode != 0)
    from portfolio_binding_checks import run_checks as binding_checks
    binding_checks(PHP, APP, TMP, env, sql, run, target_sql, source_config, target_config, target_office, ids, check)
    sql("DELETE FROM coverages WHERE id='" + coverage + "'")
    sql("DELETE FROM policies WHERE id='" + old_policy + "'")
