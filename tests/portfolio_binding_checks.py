"""Real read-only CLI checks; only called inside disposable MariaDB fixtures."""
import json
import secrets
import subprocess
import zipfile


def run_checks(PHP, APP, TMP, env, sql, run, target_sql, source_config, target_config, target_office, ids, check):
    tool = APP / 'bin/portfolio-binding-check.php'
    namespace = secrets.token_hex(16)
    coverage = secrets.token_hex(16)
    snapshot = TMP / 'binding-portfolio.zip'
    source_customer = ids['A']['customer']
    source_policy = ids['A']['policy']

    def literal_hex(value):
        return 'NULL' if value == 'NULL' else "CONVERT(0x" + value + " USING utf8mb4)"

    old_customer = sql("SELECT HEX(external_id) FROM customers WHERE id='" + source_customer + "'")
    old_policy = sql("SELECT HEX(external_id) FROM policies WHERE id='" + source_policy + "'")
    original_title = sql("SELECT HEX(title) FROM policies WHERE id='" + source_policy + "'")
    run([PHP, '-r', "$c=require getenv('TALOS_TRANSFER_TARGET');$c['environment']='staging';file_put_contents(getenv('TALOS_TRANSFER_TARGET'),'<?php return '.var_export($c,true).';');"])
    sql("INSERT INTO import_sources(id,office_id,name,mapping,last_generated_at,last_hash,updated_at) VALUES('" + namespace + "','" + ids['A']['office'] + "','binding-fixture','{}','2026-11-01 10:00:00','" + 'a' * 64 + "',UTC_TIMESTAMP())")
    sql("UPDATE customers SET external_id='" + namespace + ":CLI-C' WHERE id='" + source_customer + "'")
    sql("UPDATE policies SET external_id='" + namespace + ":CLI-P' WHERE id='" + source_policy + "'")
    sql("INSERT INTO coverages(id,policy_id,source_id,label,sum_cents,deductible,terms) VALUES('" + coverage + "','" + source_policy + "','" + namespace + "','Binding owned',NULL,'50 EUR','Fixture terms')")
    try:
        run([PHP, str(APP / 'bin/portfolio-transfer.php'), 'export', str(source_config), ids['A']['office'], str(snapshot)])
        target_sql('DELETE FROM coverages; DELETE FROM policies; DELETE FROM customers;')
        run([PHP, str(APP / 'bin/portfolio-transfer.php'), 'import', str(target_config), target_office, str(snapshot), 'apply'])
        target_policy = target_sql("SELECT id FROM policies WHERE external_id='" + namespace + ":CLI-P'")
        target_customer = target_sql("SELECT id FROM customers WHERE external_id='" + namespace + ":CLI-C'")
        target_coverage = target_sql("SELECT id FROM coverages WHERE policy_id='" + target_policy + "' AND label='Binding owned'")
        args = [PHP, str(tool), 'check', str(source_config), str(target_config), target_office, str(snapshot)]

        def report():
            return json.loads(run(args).stdout)

        configs_before = (source_config.read_bytes(), target_config.read_bytes())
        result = report()
        check('binding check recognizes exact copied identities', result['status'] == 'ready_for_plan' and result['target_matching']['customers']['matched'] == 1 and result['target_matching']['policies']['matched'] == 1)
        check('binding check identifies source-owned coverage without changing it', result['coverage_ownership']['candidates_for_source_ownership'] == 1 and target_sql("SELECT source_id IS NULL FROM coverages WHERE id='" + target_coverage + "'") == '1')
        check('binding check recognizes missing source registration', result['source_namespaces'][0]['target_status'] == 'registration_needed' and target_sql('SELECT COUNT(*) FROM import_sources') == '0')
        check('binding check preserves configs settings and source database', configs_before == (source_config.read_bytes(), target_config.read_bytes()) and target_sql("SELECT value FROM settings WHERE name='transfer_sentinel'") == 'keep-me' and sql("SELECT source_id FROM coverages WHERE id='" + coverage + "'") == namespace)
        rendered = json.dumps(result)
        check('binding check does not disclose customer contact fields or credentials', 'db_password' not in rendered and 'email' not in rendered and 'Synthetic beneficiary' not in rendered and result['database_writes'] == 0)

        duplicate = secrets.token_hex(16)
        target_sql("INSERT INTO coverages(id,policy_id,label,sum_cents,deductible,terms) SELECT '" + duplicate + "',policy_id,label,sum_cents,deductible,terms FROM coverages WHERE id='" + target_coverage + "'")
        result = report()
        check('binding check refuses ambiguous identical local coverage', result['status'] == 'needs_review' and result['coverage_ownership']['ambiguous_groups'] == 1 and result['coverage_ownership']['candidates_for_source_ownership'] == 0)
        target_sql("DELETE FROM coverages WHERE id='" + duplicate + "'")

        target_sql("INSERT INTO import_sources(id,office_id,name,mapping,updated_at) VALUES('" + duplicate + "','" + target_office + "','binding-fixture','{}',UTC_TIMESTAMP())")
        result = report()
        check('binding check reports namespace name conflicts', result['status'] == 'needs_review' and result['source_namespaces'][0]['target_status'] == 'name_conflict')
        target_sql("DELETE FROM import_sources WHERE id='" + duplicate + "'")

        target_sql("UPDATE customers SET email='local-edit@example.test' WHERE id='" + target_customer + "'")
        result = report()
        check('binding check recognizes and preserves local contact edits', result['status'] == 'ready_for_plan' and result['target_matching']['customers']['locally_changed'] == 1 and target_sql("SELECT email FROM customers WHERE id='" + target_customer + "'") == 'local-edit@example.test')
        sql("UPDATE policies SET title='Source changed after snapshot' WHERE id='" + source_policy + "'")
        result = report()
        check('binding check detects live data changed after snapshot', result['status'] == 'needs_review' and result['source_changes_since_snapshot']['policies']['changed'] == 1)
        sql("UPDATE policies SET title=" + literal_hex(original_title) + " WHERE id='" + source_policy + "'")

        target_sql("UPDATE coverages SET source_id='" + namespace + "' WHERE id='" + target_coverage + "'")
        result = report()
        check('binding check distinguishes already-linked coverage', result['coverage_ownership']['already_linked'] == 1 and result['coverage_ownership']['candidates_for_source_ownership'] == 0)
        target_sql("UPDATE coverages SET source_id=NULL WHERE id='" + target_coverage + "'")

        target_sql("INSERT INTO coverages(id,policy_id,label,terms) VALUES('" + duplicate + "','" + target_policy + "','Local manual addition','Keep me')")
        result = report()
        check('binding check preserves distinguishable local coverage additions', result['status'] == 'ready_for_plan' and result['coverage_ownership']['additional_target_coverages'] == 1 and target_sql("SELECT source_id IS NULL FROM coverages WHERE id='" + duplicate + "'") == '1')
        target_sql("DELETE FROM coverages WHERE id='" + duplicate + "'")

        target_sql("UPDATE coverages SET source_id='" + duplicate + "' WHERE id='" + target_coverage + "'")
        result = report()
        check('binding check refuses foreign coverage ownership', result['status'] == 'needs_review' and result['coverage_ownership']['foreign_ownership_groups'] == 1)
        target_sql("UPDATE coverages SET source_id=NULL WHERE id='" + target_coverage + "'")

        target_sql("UPDATE coverages SET sum_cents=0 WHERE id='" + target_coverage + "'")
        result = report()
        check('binding check distinguishes unknown from zero coverage amount', result['status'] == 'needs_review' and result['coverage_ownership']['missing_or_changed'] == 1)
        target_sql("UPDATE coverages SET sum_cents=NULL WHERE id='" + target_coverage + "'")
        sql("UPDATE import_sources SET last_generated_at=NULL WHERE id='" + namespace + "'")
        result = report()
        check('binding check reports unavailable source checkpoints', result['status'] == 'needs_review' and 'source_checkpoint_unavailable' in result['issues'])
        sql("UPDATE import_sources SET last_generated_at='2026-11-01 10:00:00' WHERE id='" + namespace + "'")
        target_sql("INSERT INTO customers(id,office_id,name,created_at,updated_at) VALUES('" + duplicate + "','" + target_office + "','Other local customer',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        target_sql("UPDATE policies SET customer_id='" + duplicate + "' WHERE id='" + target_policy + "'")
        result = report()
        check('binding check refuses mismatched policy customer relationships', result['status'] == 'needs_review' and result['target_matching']['policies']['relationship_conflicts'] == 1)
        target_sql("UPDATE policies SET customer_id='" + target_customer + "' WHERE id='" + target_policy + "'")
        target_sql("DELETE FROM customers WHERE id='" + duplicate + "'")

        extra_arg = subprocess.run(args + ['apply'], env=env, capture_output=True)
        check('binding check cannot be invoked as an apply operation', extra_arg.returncode != 0 and target_sql('SELECT COUNT(*) FROM import_sources') == '0')
        wrong_target = subprocess.run(args[:4] + [str(source_config), ids['A']['office'], str(snapshot)], env=env, capture_output=True)
        check('binding check rejects the same installation as target', wrong_target.returncode != 0)
        bad = TMP / 'bad-binding.zip'
        with zipfile.ZipFile(snapshot) as archive, zipfile.ZipFile(bad, 'w') as out:
            out.writestr('portfolio.json', archive.read('portfolio.json'))
            out.writestr('sha256.txt', '0' * 64)
        tampered = subprocess.run(args[:-1] + [str(bad)], env=env, capture_output=True)
        check('binding check rejects a tampered original snapshot', tampered.returncode != 0 and b'checksum' in tampered.stderr)

        run([PHP, '-r', "$c=require getenv('TALOS_TRANSFER_TARGET');$c['environment']='production';file_put_contents(getenv('TALOS_TRANSFER_TARGET'),'<?php return '.var_export($c,true).';');"])
        production = subprocess.run(args, env=env, capture_output=True)
        check('binding check requires a staging target', production.returncode != 0 and target_sql('SELECT COUNT(*) FROM import_sources') == '0')
    finally:
        sql("DELETE FROM coverages WHERE id='" + coverage + "'")
        sql("UPDATE customers SET external_id=" + literal_hex(old_customer) + " WHERE id='" + source_customer + "'")
        sql("UPDATE policies SET external_id=" + literal_hex(old_policy) + ",title=" + literal_hex(original_title) + " WHERE id='" + source_policy + "'")
        sql("DELETE FROM import_sources WHERE id='" + namespace + "'")
