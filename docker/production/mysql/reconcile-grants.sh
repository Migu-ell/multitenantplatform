#!/bin/bash
set -Eeuo pipefail
umask 077

required=(
    GRANT_RECONCILER_PASSWORD
    CENTRAL_WEB_PASSWORD
    CENTRAL_PROVISIONING_PASSWORD
    CENTRAL_CUTOVER_PASSWORD
    LEGACY_COPY_READER_PASSWORD
    CENTRAL_DEPLOYER_PASSWORD
    TENANT_PROVISIONER_PASSWORD
    TENANT_SESSION_REAPER_PASSWORD
    TENANT_MIGRATOR_PASSWORD
    TENANT_LIFECYCLE_LOCK_PASSWORD
    BACKUP_READER_PASSWORD
    BINLOG_ARCHIVER_PASSWORD
    BACKUP_METADATA_PASSWORD
)
if [[ "${1:-}" == "--bootstrap" ]]; then
    required+=(MYSQL_ROOT_PASSWORD)
fi

load_secret() {
    local variable="$1"
    local file_variable="${variable}_FILE"
    local default_file="/run/secrets/${variable,,}"
    local file_path="${!file_variable:-$default_file}"

    local value="${!variable:-}"
    if [[ -z "$value" ]]; then
        if [[ ! -r "$file_path" ]]; then
            echo "Required MySQL account secret is unavailable: ${variable}." >&2
            exit 78
        fi

        value="$(<"$file_path")"
    fi
    if [[ ! "$value" =~ ^[A-Za-z0-9+/=]{32,128}$ ]]; then
        echo "MySQL account secrets must be 32-128 character base64 values." >&2
        exit 78
    fi

    printf -v "$variable" '%s' "$value"
}

for variable in "${required[@]}"; do
    load_secret "$variable"
done

network_prefix="${SAAS_BACKEND_NETWORK_PREFIX:-10.248.0}"
if [[ ! "$network_prefix" =~ ^([0-9]{1,3}\.){2}[0-9]{1,3}$ ]]; then
    echo "SAAS_BACKEND_NETWORK_PREFIX must be a three-octet IPv4 prefix." >&2
    exit 78
fi
IFS=. read -r network_octet_1 network_octet_2 network_octet_3 <<<"$network_prefix"
for network_octet in "$network_octet_1" "$network_octet_2" "$network_octet_3"; do
    if ((10#$network_octet > 255)); then
        echo "SAAS_BACKEND_NETWORK_PREFIX contains an invalid IPv4 octet." >&2
        exit 78
    fi
done

expected_account_host="${network_prefix}.0/255.255.255.0"
account_host="${MYSQL_APP_ACCOUNT_HOST:-$expected_account_host}"
if [[ "$account_host" != "$expected_account_host" ]]; then
    echo "MYSQL_APP_ACCOUNT_HOST must match SAAS_BACKEND_NETWORK_PREFIX's /24 netmask." >&2
    exit 78
fi

sql_escape() {
    local escaped="${1//\\/\\\\}"
    escaped="${escaped//\'/\'\'}"
    printf '%s' "$escaped"
}

statement_file="$(mktemp)"
defaults_file="$(mktemp)"
trap 'rm -f "$statement_file" "$defaults_file"' EXIT

if [[ "${1:-}" == "--bootstrap" ]]; then
    cat >"$defaults_file" <<EOF
[client]
user=root
password=$(sql_escape "$MYSQL_ROOT_PASSWORD")
protocol=socket
EOF
else
    cat >"$defaults_file" <<EOF
[client]
user=grant_reconciler
password=$(sql_escape "$GRANT_RECONCILER_PASSWORD")
host=${MYSQL_HOST:-mysql}
port=3306
protocol=tcp
EOF
fi

user_sql() {
    local username="$1"
    local password="$2"
    local quoted_password
    quoted_password="$(sql_escape "$password")"

    cat >>"$statement_file" <<EOF
CREATE USER IF NOT EXISTS '${username}'@'${account_host}' IDENTIFIED BY '${quoted_password}';
ALTER USER '${username}'@'${account_host}' IDENTIFIED BY '${quoted_password}';
REVOKE ALL PRIVILEGES, GRANT OPTION FROM '${username}'@'${account_host}';
EOF
}

if [[ "${1:-}" != "--bootstrap" ]]; then
    required_central_tables=(
        users
        tenants
        domains
        tenant_provisioning_attempts
        tenant_database_credentials
        tenant_data_copies
        tenant_schema_deployments
        tenant_activity_logs
        tenant_storage_grants
        tenant_cutover_evidences
        jobs
        failed_jobs
        migrations
        backup_runs
        backup_artifacts
        restore_drills
    )
    missing_central_tables=()
    for table in "${required_central_tables[@]}"; do
        if [[ "$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names \
            --execute="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'central' AND table_name = '${table}'")" != "1" ]]
        then
            missing_central_tables+=("$table")
        fi
    done
    if (( ${#missing_central_tables[@]} > 0 )); then
        echo "Central migrations must complete before grant reconciliation; missing tables: ${missing_central_tables[*]}." >&2
        exit 78
    fi

    managed_accounts="'central_web','central_provisioning','central_cutover','legacy_copy_reader','central_deployer','tenant_provisioner','tenant_session_reaper','tenant_migrator','lifecycle_lock','backup_reader','binlog_archiver','backup_metadata_writer','grant_reconciler'"
    stale_accounts="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names \
        --execute="SELECT CONCAT(User, CHAR(9), Host) FROM mysql.user WHERE User IN (${managed_accounts}) AND Host <> '${account_host}' ORDER BY User, Host")"

    if [[ -n "$stale_accounts" ]]; then
        if [[ "${SAAS_DROP_STALE_MANAGED_ACCOUNTS:-false}" != "true" ]]; then
            echo "Stale managed MySQL account hosts detected; reconciliation refused." >&2
            exit 78
        fi

        while IFS=$'\t' read -r stale_user stale_host; do
            case "$stale_user" in
                central_web|central_provisioning|central_cutover|legacy_copy_reader|central_deployer|tenant_provisioner|tenant_session_reaper|tenant_migrator|lifecycle_lock|backup_reader|binlog_archiver|backup_metadata_writer|grant_reconciler) ;;
                *) echo "Unexpected stale account identity; reconciliation refused." >&2; exit 78 ;;
            esac
            printf "DROP USER IF EXISTS '%s'@'%s';\n" \
                "$(sql_escape "$stale_user")" "$(sql_escape "$stale_host")" >>"$statement_file"
        done <<<"$stale_accounts"
    fi

    stale_runtime_count="$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names \
        --execute="SELECT COUNT(*) FROM mysql.user WHERE User REGEXP '^tr_[a-f0-9]{24}$' AND Host <> '${account_host}'")"
    if [[ "$stale_runtime_count" != "0" ]]; then
        echo "Stale tenant runtime account hosts detected; rotate affected tenants before reconciliation." >&2
        exit 78
    fi
fi

user_sql central_web "$CENTRAL_WEB_PASSWORD"
user_sql central_provisioning "$CENTRAL_PROVISIONING_PASSWORD"
user_sql central_cutover "$CENTRAL_CUTOVER_PASSWORD"
user_sql legacy_copy_reader "$LEGACY_COPY_READER_PASSWORD"
user_sql central_deployer "$CENTRAL_DEPLOYER_PASSWORD"
user_sql tenant_provisioner "$TENANT_PROVISIONER_PASSWORD"
user_sql tenant_session_reaper "$TENANT_SESSION_REAPER_PASSWORD"
user_sql tenant_migrator "$TENANT_MIGRATOR_PASSWORD"
user_sql lifecycle_lock "$TENANT_LIFECYCLE_LOCK_PASSWORD"
user_sql backup_reader "$BACKUP_READER_PASSWORD"
user_sql binlog_archiver "$BINLOG_ARCHIVER_PASSWORD"
user_sql backup_metadata_writer "$BACKUP_METADATA_PASSWORD"

if [[ "${1:-}" == "--bootstrap" ]]; then
    user_sql grant_reconciler "$GRANT_RECONCILER_PASSWORD"
    cat >>"$statement_file" <<'SQL'
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW, TRIGGER ON `central`.* TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT ALL PRIVILEGES ON *.* TO 'grant_reconciler'@'172.28.0.0/255.255.255.0' WITH GRANT OPTION;
GRANT CONNECTION_ADMIN, SYSTEM_USER ON *.* TO 'grant_reconciler'@'172.28.0.0/255.255.255.0' WITH GRANT OPTION;
FLUSH PRIVILEGES;
SQL
    sed -i "s|172\\.28\\.0\\.0/255\\.255\\.255\\.0|${account_host}|g" "$statement_file"
    mysql --defaults-extra-file="$defaults_file" <"$statement_file"
    echo "MySQL bootstrap deployer account created; run migrations, then grant reconciliation."
    exit 0
fi

cat >>"$statement_file" <<'SQL'
GRANT SELECT ON `central`.`users` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT ON `central`.`tenant_activity_logs` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT ON `central`.`tenant_storage_grants` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT UPDATE (`name`, `email`, `email_verified_at`, `password`, `remember_token`, `ui_theme`, `updated_at`) ON `central`.`users` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`tenants` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`domains` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`tenant_provisioning_attempts` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_database_credentials` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_data_copies` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_schema_deployments` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_cutover_evidences` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT ON `central`.`jobs` TO 'central_web'@'172.28.0.0/255.255.255.0';
GRANT INSERT ON `central`.`failed_jobs` TO 'central_web'@'172.28.0.0/255.255.255.0';

GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenants` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`domains` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`tenant_provisioning_attempts` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_database_credentials` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_schema_deployments` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_cutover_evidences` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`jobs` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';
GRANT INSERT ON `central`.`failed_jobs` TO 'central_provisioning'@'172.28.0.0/255.255.255.0';

GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenants` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`domains` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`tenant_provisioning_attempts` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_database_credentials` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_data_copies` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_schema_deployments` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT ON `central`.`tenant_cutover_evidences` TO 'central_cutover'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`users` TO 'central_cutover'@'172.28.0.0/255.255.255.0';

GRANT SELECT ON `central`.`users` TO 'legacy_copy_reader'@'172.28.0.0/255.255.255.0';
GRANT LOCK TABLES ON `central`.* TO 'legacy_copy_reader'@'172.28.0.0/255.255.255.0';

GRANT CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW, TRIGGER ON `central`.* TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`migrations` TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `central`.`tenant_schema_deployments` TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenants` TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT UPDATE (`subscription_tier`) ON `central`.`tenants` TO 'central_deployer'@'172.28.0.0/255.255.255.0';
GRANT SELECT ON `central`.`tenant_provisioning_attempts` TO 'central_deployer'@'172.28.0.0/255.255.255.0';

GRANT CREATE, DROP ON `tenant\_%`.* TO 'tenant_provisioner'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE, DELETE ON `tenant\_%`.* TO 'tenant_provisioner'@'172.28.0.0/255.255.255.0' WITH GRANT OPTION;
GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON `tenant\_%`.* TO 'tenant_provisioner'@'172.28.0.0/255.255.255.0' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'tenant_provisioner'@'172.28.0.0/255.255.255.0';
GRANT PROCESS, CONNECTION_ADMIN ON *.* TO 'tenant_session_reaper'@'172.28.0.0/255.255.255.0';

GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, DROP, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW, TRIGGER ON `tenant\_%`.* TO 'tenant_migrator'@'172.28.0.0/255.255.255.0';

GRANT USAGE ON *.* TO 'lifecycle_lock'@'172.28.0.0/255.255.255.0';

GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON `central`.* TO 'backup_reader'@'172.28.0.0/255.255.255.0';
GRANT SHOW DATABASES, SHOW_ROUTINE, REPLICATION CLIENT, RELOAD ON *.* TO 'backup_reader'@'172.28.0.0/255.255.255.0';
GRANT RELOAD, REPLICATION CLIENT, REPLICATION SLAVE ON *.* TO 'binlog_archiver'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`backup_runs` TO 'backup_metadata_writer'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`backup_artifacts` TO 'backup_metadata_writer'@'172.28.0.0/255.255.255.0';
GRANT SELECT, INSERT, UPDATE ON `central`.`restore_drills` TO 'backup_metadata_writer'@'172.28.0.0/255.255.255.0';
FLUSH PRIVILEGES;
SQL

# The reader never receives a tenant wildcard. Reconcile exact privileges only
# for schemas carrying the canonical ownership marker; unmarked schemas abort.
while IFS= read -r backup_database; do
    [[ "$backup_database" =~ ^tenant_[a-z0-9][a-z0-9_-]*$ ]] || {
        echo 'Unsafe tenant schema returned during backup grant reconciliation.' >&2
        exit 78
    }
    printf "GRANT SELECT, SHOW VIEW, TRIGGER, EVENT ON \`%s\`.* TO 'backup_reader'@'%s';\\n" \
        "${backup_database//_/\\_}" "$account_host" >>"$statement_file"
done < <(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names --execute="SELECT table_schema FROM information_schema.tables WHERE table_name = 'tenant_database_metadata' AND table_schema LIKE 'tenant\\_%' ESCAPE '\\\\' ORDER BY table_schema")

# Dormant legacy account grants remain for installed deployment compatibility.
# Current application source has no shared-central copy command or service.
for legacy_table in \
    categories customers products quotations quotation_items sales sale_items \
    repair_jobs repair_items stock_logs packages package_items
do
    if [[ "$(mysql --defaults-extra-file="$defaults_file" --batch --skip-column-names \
        --execute="SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'central' AND table_name = '${legacy_table}'")" == "1" ]]
    then
        cat >>"$statement_file" <<SQL
GRANT SELECT ON \`central\`.\`${legacy_table}\` TO 'legacy_copy_reader'@'${account_host}';
SQL
    fi
done

# Account host is validated above. Replace only the fixed deployment netmask token.
sed -i "s|172\\.28\\.0\\.0/255\\.255\\.255\\.0|${account_host}|g" "$statement_file"
mysql --defaults-extra-file="$defaults_file" <"$statement_file"

echo "MySQL application accounts and grants reconciled."
