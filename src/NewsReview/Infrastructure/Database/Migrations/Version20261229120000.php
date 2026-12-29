<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Key vetted accounts by platform and publisher handle, so one publisher can hold an account on each platform';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE public.tiktok_account RENAME TO social_account');
        $this->addSql("ALTER TABLE public.social_account ADD COLUMN platform TEXT NOT NULL DEFAULT 'tiktok'");
        $this->addSql('ALTER TABLE public.social_account DROP CONSTRAINT tiktok_account_pkey');
        $this->addSql('ALTER TABLE public.social_account ADD CONSTRAINT social_account_pkey PRIMARY KEY (platform, publisher_handle)');
        $this->addSql('ALTER TABLE public.social_account RENAME CONSTRAINT tiktok_account_official_is_grounded TO social_account_official_is_grounded');

        $this->addSql(<<<SQL
COMMENT ON TABLE public.social_account IS
    'Accounts vetted for mention in a published caption, keyed by platform and by the publisher handle the rankings use'
SQL);

        $this->addSql(<<<SQL
COMMENT ON COLUMN public.social_account.platform IS
    'The platform the account is held on'
SQL);
    }

    // The single key has no room for other platforms, and keeping their rows would pass them off as TikTok accounts.
    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM public.social_account WHERE platform <> 'tiktok'");
        $this->addSql('ALTER TABLE public.social_account DROP CONSTRAINT social_account_pkey');
        $this->addSql('ALTER TABLE public.social_account DROP COLUMN platform');
        $this->addSql('ALTER TABLE public.social_account ADD CONSTRAINT tiktok_account_pkey PRIMARY KEY (publisher_handle)');
        $this->addSql('ALTER TABLE public.social_account RENAME CONSTRAINT social_account_official_is_grounded TO tiktok_account_official_is_grounded');
        $this->addSql('ALTER TABLE public.social_account RENAME TO tiktok_account');

        $this->addSql(<<<SQL
COMMENT ON TABLE public.tiktok_account IS
    'Accounts vetted for mention in a published caption, keyed by the publisher handle the rankings use'
SQL);
    }
}
