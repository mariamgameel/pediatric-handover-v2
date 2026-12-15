# Single-domain post-deploy smoke test for Pediatric Handover System (Windows PowerShell 5.1+)
# Usage:
#   .\scripts\smoke-test.ps1 https://brave-azure-porcupine-93.hostingersite.com
#   .\scripts\smoke-test.ps1 https://brave-azure-porcupine-93.hostingersite.com -Email admin@example.com -Password 'YourPassword'

param(
    [Parameter(Mandatory = $true, Position = 0)]
    [string]$Site,

    [Parameter(Mandatory = $false)]
    [string]$Email = "",

    [Parameter(Mandatory = $false)]
    [string]$Password = ""
)

$ErrorActionPreference = "Stop"
[System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072

$BaseUrl = $Site.TrimEnd("/")
$PassCount = 0
$FailCount = 0

function Report-Pass([string]$Message) {
    Write-Output "PASS: $Message"
    $script:PassCount++
}

function Report-Fail([string]$Message) {
    Write-Output "FAIL: $Message"
    $script:FailCount++
}

function Invoke-RawHttp {
    param(
        [string]$Url,
        [string]$Method = "GET",
        [hashtable]$Headers = @{},
        [string]$Body = $null
    )

    $request = [System.Net.HttpWebRequest]::Create($Url)
    $request.Method = $Method
    $request.AllowAutoRedirect = $false
    $request.Timeout = 20000

    foreach ($k in $Headers.Keys) {
        if ($k -ieq "Accept") {
            $request.Accept = $Headers[$k]
        } elseif ($k -ieq "Content-Type") {
            $request.ContentType = $Headers[$k]
        } else {
            $request.Headers.Add($k, $Headers[$k])
        }
    }

    if (-not [string]::IsNullOrEmpty($Body)) {
        $bytes = [System.Text.Encoding]::UTF8.GetBytes($Body)
        $request.ContentLength = $bytes.Length
        $stream = $request.GetRequestStream()
        $stream.Write($bytes, 0, $bytes.Length)
        $stream.Close()
    }

    $response = $null
    try {
        $response = [System.Net.HttpWebResponse]$request.GetResponse()
    } catch [System.Net.WebException] {
        if ($_.Exception.Response -ne $null) {
            $response = [System.Net.HttpWebResponse]$_.Exception.Response
        } else {
            return @{ StatusCode = 0; Headers = @{}; Body = $_.Exception.Message }
        }
    }

    $statusCode = [int]$response.StatusCode
    $respHeaders = @{}
    foreach ($key in $response.Headers.AllKeys) {
        $respHeaders[$key.ToLowerInvariant()] = $response.Headers[$key]
    }

    $reader = New-Object System.IO.StreamReader($response.GetResponseStream())
    $respBody = $reader.ReadToEnd()
    $reader.Close()
    $response.Close()

    return @{
        StatusCode = $statusCode
        Headers    = $respHeaders
        Body       = $respBody
    }
}

Write-Output "Running smoke tests against $BaseUrl..."

# 1. SPA root and deep-link fallback return 200
$rootResp = Invoke-RawHttp -Url "$BaseUrl/"
if ($rootResp.StatusCode -eq 200) {
    Report-Pass "GET / returned 200"
} else {
    Report-Fail "GET / returned $($rootResp.StatusCode) (expected 200)"
}

$patientsResp = Invoke-RawHttp -Url "$BaseUrl/patients"
if ($patientsResp.StatusCode -eq 200) {
    Report-Pass "GET /patients returned 200 (SPA fallback)"
} else {
    Report-Fail "GET /patients returned $($patientsResp.StatusCode) (expected 200)"
}

# 2. /api/v1/auth/me without token returns 401 JSON envelope
$meResp = Invoke-RawHttp -Url "$BaseUrl/api/v1/auth/me" -Headers @{ "Accept" = "application/json" }
$meJsonOk = $false
try {
    $parsedMe = $meResp.Body | ConvertFrom-Json
    if ($parsedMe.success -eq $false -and $parsedMe.error.code -eq "unauthenticated") {
        $meJsonOk = $true
    }
} catch {
    $meJsonOk = $false
}

if ($meResp.StatusCode -eq 401 -and $meJsonOk) {
    Report-Pass "GET /api/v1/auth/me (no token) returned 401 JSON envelope (unauthenticated)"
} else {
    Report-Fail "GET /api/v1/auth/me (no token) returned $($meResp.StatusCode) or unexpected JSON envelope"
}

# 3. Sensitive paths and disabled docs must return 403 or 404 (never 200)
$blockedPaths = @(
    "/.env",
    "/composer.json",
    "/laravel/.env",
    "/laravel/storage/logs/laravel.log",
    "/laravel/vendor/autoload.php",
    "/docs/api",
    "/api/docs"
)

foreach ($path in $blockedPaths) {
    $resp = Invoke-RawHttp -Url "$BaseUrl$path" -Headers @{ "Accept" = "application/json" }
    if ($resp.StatusCode -eq 403 -or $resp.StatusCode -eq 404) {
        Report-Pass "GET $path blocked with $($resp.StatusCode)"
    } else {
        Report-Fail "GET $path returned $($resp.StatusCode) (expected 403 or 404)"
    }
}

# 4. Security headers on SITE/ and Cache-Control: no-store on /api/v1/auth/me
$requiredHeaders = @(
    "content-security-policy",
    "strict-transport-security",
    "x-content-type-options",
    "referrer-policy"
)

foreach ($hdr in $requiredHeaders) {
    if ($rootResp.Headers.ContainsKey($hdr) -and -not [string]::IsNullOrWhiteSpace($rootResp.Headers[$hdr])) {
        Report-Pass "GET / includes header $hdr"
    } else {
        Report-Fail "GET / missing header $hdr"
    }
}

if ($meResp.Headers.ContainsKey("cache-control") -and $meResp.Headers["cache-control"] -match "no-store") {
    Report-Pass "GET /api/v1/auth/me includes Cache-Control: no-store"
} else {
    Report-Fail "GET /api/v1/auth/me missing Cache-Control: no-store"
}

# 5. Optional authenticated login + Bearer token check (never prints token or password)
if (-not [string]::IsNullOrWhiteSpace($Email) -and -not [string]::IsNullOrWhiteSpace($Password)) {
    $loginBody = @{
        email       = $Email
        password    = $Password
        device_name = "smoke-test"
    } | ConvertTo-Json -Compress

    $loginResp = Invoke-RawHttp -Url "$BaseUrl/api/v1/auth/login" -Method "POST" -Headers @{
        "Accept"       = "application/json"
        "Content-Type" = "application/json"
    } -Body $loginBody

    if ($loginResp.StatusCode -eq 200) {
        Report-Pass "POST /api/v1/auth/login succeeded (200)"
        $token = $null
        try {
            $loginParsed = $loginResp.Body | ConvertFrom-Json
            $token = $loginParsed.data.token
        } catch {
            $token = $null
        }

        if (-not [string]::IsNullOrWhiteSpace($token)) {
            $authMeResp = Invoke-RawHttp -Url "$BaseUrl/api/v1/auth/me" -Headers @{
                "Accept"        = "application/json"
                "Authorization" = "Bearer $token"
            }
            $authMeOk = $false
            try {
                $authMeParsed = $authMeResp.Body | ConvertFrom-Json
                if ($authMeParsed.success -eq $true) {
                    $authMeOk = $true
                }
            } catch {
                $authMeOk = $false
            }

            if ($authMeResp.StatusCode -eq 200 -and $authMeOk) {
                Report-Pass "GET /api/v1/auth/me with Bearer token returned 200 (Authorization header reached PHP)"
            } else {
                Report-Fail "GET /api/v1/auth/me with Bearer token returned $($authMeResp.StatusCode) (check Authorization header forwarding)"
            }

            # Revoke the temporary smoke-test token
            $null = Invoke-RawHttp -Url "$BaseUrl/api/v1/auth/logout" -Method "POST" -Headers @{
                "Accept"        = "application/json"
                "Authorization" = "Bearer $token"
            }
        } else {
            Report-Fail "POST /api/v1/auth/login did not return a Bearer token"
        }
    } else {
        Report-Fail "POST /api/v1/auth/login returned $($loginResp.StatusCode) (expected 200)"
    }
}

Write-Output ""
Write-Output "Summary: $PassCount passed, $FailCount failed"
if ($FailCount -gt 0) {
    exit 1
}
