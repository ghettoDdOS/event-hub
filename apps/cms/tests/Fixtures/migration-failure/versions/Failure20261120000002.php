<?php

namespace Sprint\Migration;

final class Failure20261120000002 extends Version
{
    public function up(): void
    {
        echo "CMS_GATE_SECRET_SENTINEL raw echo\n";
        fwrite(STDOUT, "CMS_GATE_SECRET_SENTINEL raw stdout\n");
        fwrite(STDERR, "CMS_GATE_SECRET_SENTINEL raw stderr\n");
        throw new \RuntimeException('CMS_GATE_SECRET_SENTINEL exception');
    }
}
