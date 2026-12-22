<?php
declare(strict_types=1);

namespace App\Infrastructure\Http\Controller;

use App\Infrastructure\Http\JsonResponder;
use App\Infrastructure\TripInvoiceExport;
use Psr\Http\Message\{ResponseInterface as Response,ServerRequestInterface as Request};

final readonly class TripInvoiceController
{
    public function __construct(private TripInvoiceExport $export) {}

    public function preview(Request $request,Response $response,string $id): Response
    {
        $preview = $this->export->preview((int)$id);
        $allowed = [];
        foreach ($preview['charges'] as $charge) {
            if ($charge['problem']==='' && $charge['status']==='') {
                $allowed[$charge['version']] = $charge['member'];
            }
        }
        $_SESSION['invoice_preview'] = ['trip'=>$id,'expires'=>time()+900,'allowed'=>$allowed];
        return JsonResponder::write($response,$preview);
    }

    public function create(Request $request,Response $response,string $id): Response
    {
        $input = (array)$request->getParsedBody();
        $preview = $_SESSION['invoice_preview'] ?? null;
        $version = $input['version'] ?? null;
        $key = $input['key'] ?? null;
        if (!is_array($preview) || ($preview['trip'] ?? null)!==$id || !is_int($preview['expires'] ?? null)
            || $preview['expires']<time() || !is_string($version) || !is_string($key)
            || !is_array($preview['allowed'] ?? null) || !is_string($preview['allowed'][$version] ?? null)) {
            throw new \App\Application\AccessException('invoice_preview_required',409);
        }
        $result = $this->export->create((int)$id,$key,$version,$preview['allowed'][$version]);
        return JsonResponder::write($response,$result);
    }
}
