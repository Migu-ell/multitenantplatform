param(
    [Parameter(Position=0, Mandatory=$true)]
    [ValidateSet('build','stage','prepare','status','login','publish','deploy-check','deploy','install-deployer','stop-staging')]
    [string]$Command,
    [Parameter(Position=1)][string]$ReleaseId = 'latest',
    [switch]$Keep,
    [string]$StagingState,
    [string]$SshKey = 'C:\Azure\mtp-deployment_key.pem',
    [string]$Repository
)

$ErrorActionPreference = 'Stop'
if (-not $Repository) {
    $Repository = if ($PSScriptRoot.StartsWith('\\wsl')) {
        Join-Path $PSScriptRoot '..'
    } else {
        '\\wsl.localhost\Ubuntu\home\miguel\saas_capstone-ui-backend-merge'
    }
}
$repo = (Get-Item -LiteralPath $Repository).FullName
if ($repo -notmatch '^\\\\wsl(?:\.localhost|\$)\\(?<distribution>[^\\]+)\\(?<folder>.+)$') {
    throw 'Run this wrapper from the repository in WSL (\\wsl.localhost\Ubuntu\...).'
}
$distribution = $Matches.distribution
$linuxRepo = '/' + $Matches.folder.Replace('\','/')
$remote = 'mtpadmin@48.193.43.138'
$sshOptions = @('-o','BatchMode=yes','-o','StrictHostKeyChecking=yes','-o','ConnectTimeout=15','-i',$SshKey)
if ($ReleaseId -notmatch '^[a-z0-9][a-z0-9-]{0,79}$') { throw 'Invalid release ID.' }

function Invoke-Release([string[]]$Arguments) {
    & wsl.exe -d $distribution --cd $linuxRepo python3 -B scripts/release.py @Arguments
    if ($LASTEXITCODE -ne 0) { throw 'Release command failed; production was not automatically deployed.' }
}

switch ($Command) {
    'build' { Invoke-Release @('build'); return }
    'stage' {
        $arguments = @('stage',$ReleaseId)
        if ($Keep) { $arguments += '--keep' }
        Invoke-Release $arguments
        return
    }
    'prepare' {
        Invoke-Release @('build')
        $arguments = @('stage','latest')
        if ($Keep) { $arguments += '--keep' }
        Invoke-Release $arguments
        return
    }
    'status' { Invoke-Release @('status',$ReleaseId); return }
    'login' { Invoke-Release @('login'); return }
    'publish' { Invoke-Release @('publish',$ReleaseId); return }
    'stop-staging' {
        if ($StagingState -notmatch '^/tmp/saas-staging-[A-Za-z0-9_-]+$') { throw 'Provide the exact retained /tmp/saas-staging-... path.' }
        & wsl.exe -d $distribution --cd $linuxRepo python3 -B scripts/staging.py --stop $StagingState
        if ($LASTEXITCODE -ne 0) { throw 'Staging cleanup refused or failed.' }
        return
    }
    'install-deployer' {
        $source = Join-Path $repo 'scripts\deploy-release.py'
        $checksum = (Get-FileHash -LiteralPath $source -Algorithm SHA256).Hash.ToLowerInvariant()
        & scp @sshOptions $source "${remote}:/home/mtpadmin/mtp-deploy.pending.py"
        if ($LASTEXITCODE -ne 0) { throw 'Deployer transfer failed.' }
        $install = "set -eu; printf '%s\n' '$checksum  /home/mtpadmin/mtp-deploy.pending.py' | sha256sum -c -; sudo -n install -o root -g root -m 0755 /home/mtpadmin/mtp-deploy.pending.py /usr/local/sbin/mtp-deploy"
        & ssh @sshOptions $remote $install
        if ($LASTEXITCODE -ne 0) { throw 'Deployer installation failed.' }
        Write-Output 'Installed the reusable VM deploy command. No app release was deployed.'
        return
    }
}

# Publication validation happens on the laptop before a manifest is transferred.
$statusJson = & wsl.exe -d $distribution --cd $linuxRepo python3 -B scripts/release.py status $ReleaseId
if ($LASTEXITCODE -ne 0) { throw 'Cannot read release status.' }
$release = ($statusJson -join "`n") | ConvertFrom-Json
if (-not $release.published -or $release.staging_status -ne 'passed') { throw 'Build, stage and publish this release first.' }
$actualId = [string]$release.release_id
if ($actualId -notmatch '^[a-z0-9][a-z0-9-]{0,79}$') { throw 'Unexpected release identity.' }
$manifest = Join-Path $repo "storage\app\private\releases\$actualId\release.json"
$checksum = (Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash.ToLowerInvariant()
$remoteManifest = "/home/mtpadmin/mtp-release-$actualId.json"
& scp @sshOptions $manifest "${remote}:$remoteManifest"
if ($LASTEXITCODE -ne 0) { throw 'Release manifest transfer failed.' }
$check = if ($Command -eq 'deploy-check') { ' --check' } else { '' }
$invoke = "set -eu; printf '%s\n' '$checksum  $remoteManifest' | sha256sum -c -; sudo -n /usr/local/sbin/mtp-deploy $remoteManifest$check"
& ssh @sshOptions $remote $invoke
if ($LASTEXITCODE -ne 0) { throw 'VM deployment/preflight failed. Read the preceding result before retrying.' }
