<?php
declare(strict_types=1);

namespace App\NewsReview\Infrastructure\Database\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101090000 extends AbstractMigration
{
    private const RENAMED = [
        [
            'did' => 'did:plc:6b66t3n65h3v2rdz3yjoombc',
            'from' => 'lvslmedia.bsky.social',
            'to' => 'integrale.fr',
            'fromName' => '"Le Vent Se Lève"',
            'toName' => '"L\'Intégrale"',
            'avatar' => 'bafkreigfrhxna6sx3gw6nadsctzyek53kptiwqtxmkbvsptx6wjd3pewge',
        ],
        [
            'did' => 'did:plc:mndkrgnypgolpap7uu7vhnbp',
            'from' => 'socialter.bsky.social',
            'to' => 'socialter.fr',
            'fromName' => '"Socialter"',
            'toName' => '"Socialter"',
            'avatar' => 'bafkreifdcqpj3zwpyedbfwwcx6gtc6u3g3r6jq2sgl45jz4znbkt3h5ofi',
        ],
    ];

    public function getDescription(): string
    {
        return 'Move two outlets, and the accounts vetted for them, to the handles they now publish under';
    }

    public function up(Schema $schema): void
    {
        foreach (self::RENAMED as $outlet) {
            $this->rename($outlet['did'], $outlet['from'], $outlet['to'], $outlet['toName']);
            $this->addSql(
                "UPDATE weaving_user SET usr_avatar = :avatar WHERE usr_twitter_id = :did AND COALESCE(TRIM(usr_avatar), '') = ''",
                [
                    'avatar' => sprintf('https://cdn.bsky.app/img/avatar/plain/%s/%s', $outlet['did'], $outlet['avatar']),
                    'did' => $outlet['did'],
                ],
            );
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::RENAMED as $outlet) {
            $this->rename($outlet['did'], $outlet['to'], $outlet['from'], $outlet['fromName']);
        }
    }

    private function rename(string $did, string $from, string $to, string $name): void
    {
        $this->addSql(<<<'SQL'
UPDATE weaving_user SET
    usr_twitter_username = :to,
    usr_user_name = CASE WHEN usr_user_name = :from THEN :to ELSE usr_user_name END,
    usr_username_canonical = CASE WHEN usr_username_canonical = :from THEN :to ELSE usr_username_canonical END,
    url = CASE WHEN url = :from THEN :to ELSE url END,
    usr_full_name = :name
WHERE usr_twitter_id = :did
  AND usr_twitter_username = :from
SQL, ['did' => $did, 'from' => $from, 'to' => $to, 'name' => base64_encode($name)]);

        $this->addSql(<<<'SQL'
UPDATE social_account AS vetted SET publisher_handle = :to
WHERE vetted.publisher_handle = :from
  AND NOT EXISTS (
      SELECT 1 FROM social_account AS present
      WHERE present.platform = vetted.platform
        AND present.publisher_handle = :to
  )
SQL, ['from' => $from, 'to' => $to]);
    }
}
