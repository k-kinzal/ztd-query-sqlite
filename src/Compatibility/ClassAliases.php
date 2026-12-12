<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

/**
 * Former public names of classes moved into responsibility namespaces.
 *
 * A former name becomes an alias as soon as either name is autoloaded, so a
 * parameter or return type declared with a former name accepts the relocated
 * class while no implementation is loaded during Composer bootstrap.
 *
 * @var array<class-string, string>
 */
$formerNames = [
    ZtdQuery\Platform\Sqlite\Connection\Parameter\SqlitePdoParameterBindingCompiler::class => 'ZtdQuery\\Platform\\Sqlite\\SqlitePdoParameterBindingCompiler',
    ZtdQuery\Platform\Sqlite\Connection\Result\SqlitePdoResultColumnTypeResolver::class => 'ZtdQuery\\Platform\\Sqlite\\SqlitePdoResultColumnTypeResolver',
    ZtdQuery\Platform\Sqlite\Connection\SqliteErrorClassifier::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteErrorClassifier',
    ZtdQuery\Platform\Sqlite\Rewrite\GeneratedColumn\SqliteGeneratedColumnProjector::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteGeneratedColumnProjector',
    ZtdQuery\Platform\Sqlite\Rewrite\SqliteQueryGuard::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteQueryGuard',
    ZtdQuery\Platform\Sqlite\Rewrite\SqliteRewriter::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteRewriter',
    ZtdQuery\Platform\Sqlite\Rewrite\Transformer\SelectTransformer::class => 'ZtdQuery\\Platform\\Sqlite\\Transformer\\SelectTransformer',
    ZtdQuery\Platform\Sqlite\Schema\SqliteColumnTypeMapper::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteColumnTypeMapper',
    ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaParser::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteSchemaParser',
    ZtdQuery\Platform\Sqlite\Schema\SqliteSchemaReflector::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteSchemaReflector',
    ZtdQuery\Platform\Sqlite\Schema\View\SqliteViewDefinitionParser::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteViewDefinitionParser',
    ZtdQuery\Platform\Sqlite\Shadow\Mutation\Table\AlterTableMutation::class => 'ZtdQuery\\Platform\\Sqlite\\Mutation\\AlterTableMutation',
    ZtdQuery\Platform\Sqlite\Shadow\SqliteMutationResolver::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteMutationResolver',
    ZtdQuery\Platform\Sqlite\Sql\SqliteIdentifierQuoter::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteIdentifierQuoter',
    ZtdQuery\Platform\Sqlite\Sql\Transaction\SqliteTransactionStatementParser::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteTransactionStatementParser',
    ZtdQuery\Platform\Sqlite\Sql\Value\SqliteCastRenderer::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteCastRenderer',
    ZtdQuery\Platform\Sqlite\Sql\Value\SqliteValueRenderer::class => 'ZtdQuery\\Platform\\Sqlite\\SqliteValueRenderer',
];
$currentNames = array_flip($formerNames);

spl_autoload_register(static function (string $class) use ($formerNames, $currentNames): void {
    $current = $currentNames[$class] ?? $class;
    $former = $formerNames[$current] ?? null;
    if ($former === null) {
        return;
    }
    if (!class_exists($current, false)) {
        foreach (ClassLoader::getRegisteredLoaders() as $loader) {
            if ($loader->loadClass($current) === true) {
                break;
            }
        }
    }
    if (class_exists($current, false) && !class_exists($former, false)) {
        class_alias($current, $former);
    }
}, true, true);
