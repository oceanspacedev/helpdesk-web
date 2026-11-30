<?php

namespace App\Services\Integrations\External;

/**
 * Sistem eksternal belum menyediakan GET {base}/tickets (kontrak v1.3),
 * mis. Modul versi lama membalas 404/405. Pemanggil kembali memakai jejak
 * pengajuan yang tercatat di helpdesk.
 */
class ExternalListUnsupportedException extends ExternalSystemException {}
