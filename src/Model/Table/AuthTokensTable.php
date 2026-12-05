<?php
declare(strict_types=1);

namespace App\Model\Table;

use Cake\ORM\Table;

class AuthTokensTable extends Table
{
    use ResolvesTableNameTrait;

    public function initialize(array $config): void
    {
        parent::initialize($config);

        $this->setTable($this->resolveTableName('auth_tokens', 'auth_token'));
        $this->setPrimaryKey('id');

        $this->addBehavior('Timestamp', [
            'events' => [
                'Model.beforeSave' => [
                    'created_at' => 'new',
                ],
            ],
        ]);

        $this->belongsTo('Users', [
            'foreignKey' => 'user_id',
            'joinType' => 'INNER',
        ]);
    }
}
