$syncServices = @(
    "pos-scheduler",
    "pos-worker",
    "pos-worker-mssql",
    "pos-worker-sale-order-sale-bill"
)

$results = foreach ($svc in $syncServices) {

    $appDir = ""
    
    try {
        $appDir = (nssm get $svc AppDirectory 2>$null)
    } catch {}

    [PSCustomObject]@{
        ServiceName = $svc
        AppDirectory = $appDir
    }
}

$results | Format-List