<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202124834 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One translation subscription per (target, callback, client ref); babel str_tr: marking column, one row per (string, locale)';
    }

    public function up(Schema $schema): void
    {
        // A subscriber can register the same text under several of its own keys; each must be told.
        $this->addSql('DROP INDEX subscription_uq');
        $this->addSql('CREATE UNIQUE INDEX subscription_uq ON translation_subscription (target_key, callback_url, client_ref)');

        // babel-bundle: str_tr.status became the str_tr workflow marking; engine left the unique key.
        $this->addSql('DROP INDEX str_tr_uq');
        $this->addSql('ALTER TABLE str_tr RENAME COLUMN status TO marking');
        $this->addSql('CREATE UNIQUE INDEX str_tr_uq ON str_tr (str_code, target_locale)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX subscription_uq');
        $this->addSql('CREATE UNIQUE INDEX subscription_uq ON translation_subscription (target_key, callback_url)');

        $this->addSql('DROP INDEX str_tr_uq');
        $this->addSql('ALTER TABLE str_tr RENAME COLUMN marking TO status');
        $this->addSql('CREATE UNIQUE INDEX str_tr_uq ON str_tr (str_code, target_locale, engine)');
    }
}
