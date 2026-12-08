[CmdletBinding()]
param([ValidateRange(1, 65535)][int]$Port = 9000)

$ErrorActionPreference = 'Stop'
$endpoint = "http://127.0.0.1:$Port/"
try {
    $request = [Net.HttpWebRequest]::Create($endpoint)
    $request.Method = 'GET'
    $request.Proxy = $null
    $request.AllowAutoRedirect = $false
    $request.Timeout = 5000
    $request.ReadWriteTimeout = 5000
    $response = $request.GetResponse()
    try {
        $reader = [IO.StreamReader]::new($response.GetResponseStream())
        try {
            $buffer = [char[]]::new(512)
            $count = $reader.Read($buffer, 0, $buffer.Length)
            $sample = [string]::new($buffer, 0, $count)
        } finally { $reader.Dispose() }
        if ($sample -notmatch '(?i)\bTally\b|TallyPrime') {
            throw 'The expected Tally HTTP response was not identified on this port.'
        }
    } finally { $response.Dispose() }
    Write-Output "Tally HTTP is reachable on $endpoint. No company data was requested."
} catch {
    Write-Error "Tally could not be confirmed on $endpoint. Check that TallyPrime is open and its HTTP server is enabled."
}
