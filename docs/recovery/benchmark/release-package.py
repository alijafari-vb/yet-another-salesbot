"""Build and rehearse a reproducible installation archive from a frozen release commit."""

import argparse
import hashlib
import json
import os
from pathlib import Path, PurePosixPath
import re
import runpy
import secrets
import subprocess
import tarfile
import tempfile

from run import SYSTEM_SCHEMAS, mysql, prepare_config, run, schema


MIGRATION = runpy.run_path(str(Path(__file__).with_name('run-migration-rollback.py')))
PREFLIGHT = MIGRATION['PREFLIGHT']
BASELINE = MIGRATION['BASELINE']
RELEASE = '2.7-rc1'
PREFIX = f'yasb-{RELEASE}'
INSTALL_FILES = {'config.php', 'install.sh', 'installer/index.php', 'docker-compose.yml',
                 'docker/entrypoint.sh', 'docker/php-entrypoint-configure.php', 'table.php',
                 'panel/login.php', 'vendor/autoload.php', 'scripts/release-evidence.php'}


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def sha256(path):
    with path.open('rb') as file:
        return hashlib.file_digest(file, 'sha256').hexdigest()


def build(repo, revision, archive):
    """Use Git's archived tree and a gzip header with no filename or build timestamp."""
    with tempfile.TemporaryDirectory(prefix='r905-build-', dir=archive.parent) as temp:
        tar = Path(temp) / 'source.tar'
        compressed = Path(temp) / 'source.tar.gz'
        run(['git', '-C', str(repo), 'archive', '--format=tar', f'--prefix={PREFIX}/', '-o', str(tar), revision])
        with compressed.open('xb') as output:
            subprocess.run(['gzip', '-n', '-9', '-c', str(tar)], stdout=output, check=True, timeout=60)
        digest = sha256(compressed)
        if archive.exists():
            require(archive.is_file() and not archive.is_symlink() and sha256(archive) == digest,
                    'The existing package does not match the frozen Git tree')
        else:
            os.link(compressed, archive)
    return digest


def inspect(archive, revision):
    files = set()
    with tarfile.open(archive, 'r:gz') as package:
        require(package.pax_headers.get('comment') == revision, 'Missing or unexpected archive commit')
        for entry in package:
            path = PurePosixPath(entry.name)
            require(path.parts and path.parts[0] == PREFIX and '..' not in path.parts,
                    'An archive path was outside the package root')
            require(entry.isdir() or entry.isreg(), 'The archive includes an unexpected file type')
            if entry.isreg():
                name = str(path.relative_to(PREFIX))
                require(name not in files and '.git' not in path.parts and '.env' not in path.parts,
                        'The archive contains a duplicate path or working configuration')
                files.add(name)
        require(INSTALL_FILES <= files, 'The package is missing installation or runtime files')
        config = package.extractfile(f'{PREFIX}/config.php').read().decode()
        for key in ('dbname', 'usernamedb', 'passworddb', 'dbhost', 'APIKEY'):
            require(re.search(rf'^\${key}\s*=\s*\'\';', config, re.MULTILINE),
                    f'The packaged configuration does not have a blank {key}')
        legacy_version = package.extractfile(f'{PREFIX}/version').read().decode().strip()
    return {'release': RELEASE, 'legacy_runtime_version': legacy_version, 'candidate': revision,
            'prefix': PREFIX, 'filename': archive.name, 'bytes': archive.stat().st_size, 'files': len(files),
            'sha256': sha256(archive), 'reproduced_from_git': True}


def unpack(archive, target):
    with tempfile.TemporaryDirectory(prefix='r905-extract-', dir=target.parent) as root:
        with tarfile.open(archive, 'r:gz') as package:
            package.extractall(root, filter='data')
        (Path(root) / PREFIX).rename(target)


def provision(archive, executable):
    """Run the shipped Docker config entry point before installing an empty local database."""
    database = 'yasb_package_' + secrets.token_hex(4)
    with tempfile.TemporaryDirectory(prefix='r905-configure-') as name, schema(database):
        work = Path(name)
        root = work / 'clean'
        unpack(archive, root)
        env = PREFLIGHT['fixture_environment'](database)
        template_env = dict(env, DB_HOST=env['YASB_BENCH_DB_HOST'], DB_NAME=database, DB_USER='root',
                            DB_PASS=env['MYSQL_PWD'], DOMAIN='fixture.invalid', TELEGRAM_BOT_TOKEN='',
                            TELEGRAM_ADMIN_ID='', URL_PATH='faoxima')
        run(['php', 'docker/php-entrypoint-configure.php'], cwd=root, env=template_env)
        (root / 'config.php').chmod(0o600)
        installed = PREFLIGHT['release_cli'](root, env)
        catalog = MIGRATION['fingerprint'](database, (root / MIGRATION['CATALOG']).read_text())
        with PREFLIGHT['fpm_application'](work, root, env, executable) as address:
            web = PREFLIGHT['verify_panel_profile'](address, root)
        return {'docker_config_entrypoint': True, 'database': installed['database'], 'catalog': catalog, 'web': web}


def rehearse(repo, revision, archive, executable):
    require(os.environ.get('MYSQL_PWD') and os.getuid() != 0,
            'Use an unprivileged user and the disposable database password')
    require(not (set(mysql('SHOW DATABASES').splitlines()) - SYSTEM_SCHEMAS),
            'Use a disposable local database with only system schemas')
    configured = provision(archive, executable)

    def candidate(target):
        unpack(archive, target)
        prepare_config(target)

    recovery = MIGRATION['rehearse'](repo, BASELINE, revision, executable, unpack_candidate=candidate)
    require(configured['catalog'] == recovery['snapshots']['after_late_writes']['catalog'],
            'The configured package and migrated package yielded different schema catalogs')
    return {'provisioned_package': configured, 'migration_and_rollback': recovery, 'candidate_restart_preserved_snapshot': True}


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--repo', type=Path, default=Path.cwd())
    parser.add_argument('--ref', required=True)
    parser.add_argument('--archive', type=Path, required=True)
    parser.add_argument('--php-fpm', default='php-fpm8.3')
    parser.add_argument('--build-only', action='store_true')
    args = parser.parse_args()
    repo = args.repo.resolve()
    archive = args.archive.absolute()
    require(archive.name == f'{PREFIX}.tar.gz', f'Use the package filename {PREFIX}.tar.gz')
    revision = run(['git', '-C', str(repo), 'rev-parse', '--verify', '--end-of-options', args.ref + '^{commit}']).strip()
    digest = build(repo, revision, archive)
    manifest = inspect(archive, revision)
    require(manifest['sha256'] == digest, 'The archive changed after verification')
    report = {'package': manifest}
    if not args.build_only:
        report['rehearsal'] = rehearse(repo, revision, archive, args.php_fpm)
    print(json.dumps(report, indent=2))


if __name__ == '__main__':
    main()
