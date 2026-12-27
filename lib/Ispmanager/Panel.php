<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

/** The shared core's view of ISPmanager for ONE customer; used by the page and the background job alike. */
final class Panel implements \SslPlugin\Panel\Panel
{
    private ?Domains $domains = null;
    private ?Sites $sites     = null;

    public function __construct(private readonly Calls $channel, private readonly string $home, private readonly string $storeFolder)
    {
    }

    public function keys(string $label = ''): \SslPlugin\Panel\Keys
    {
        return new Keys($this->storeFolder, $this->sites());
    }

    public function domains(): Domains
    {
        return $this->domains ??= new Domains($this->channel, $this->home);
    }

    public function sites(): Sites
    {
        return $this->sites ??= new Sites($this->channel, $this->domains());
    }

    /** The core's writer: only below the customer's home, only .txt files, never through a link. */
    public function proofFiles(): \SslPlugin\Panel\ProofFiles
    {
        return new \SslPlugin\Cpanel\ProofFile($this->home);
    }

    public function proofZones(): ProofZones
    {
        return new ProofZones($this->channel);
    }
}
