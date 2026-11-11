<?php

namespace Mindshape\MindshapeSeo\Domain\Repository;

/***************************************************************
 *  Copyright notice
 *
 *  (c) 2026 Daniel Dorndorf <dorndorf@mindshape.de>
 *
 *  All rights reserved
 *
 *  This script is part of the TYPO3 project. The TYPO3 project is
 *  free software; you can redistribute it and/or modify
 *  it under the terms of the GNU General Public License as published by
 *  the Free Software Foundation; either version 3 of the License, or
 *  (at your option) any later version.
 *
 *  The GNU General Public License can be found at
 *  http://www.gnu.org/copyleft/gpl.html.
 *
 *  This script is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *  GNU General Public License for more details.
 *
 *  This copyright notice MUST APPEAR in all copies of the script!
 ***************************************************************/

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception as DBALException;
use Doctrine\DBAL\ParameterType;
use Mindshape\MindshapeSeo\Domain\Model\Configuration;
use Mindshape\MindshapeSeo\Utility\DatabaseUtility;
use TYPO3\CMS\Core\Database\Query\Restriction\DeletedRestriction;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\DomainObject\AbstractDomainObject;
use TYPO3\CMS\Extbase\Persistence\Exception\IllegalObjectTypeException;
use TYPO3\CMS\Extbase\Persistence\Exception\UnknownObjectException;
use TYPO3\CMS\Extbase\Persistence\Generic\Mapper\DataMapper;
use TYPO3\CMS\Extbase\Persistence\Generic\Typo3QuerySettings;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use TYPO3\CMS\Extbase\Persistence\Repository;

class ConfigurationRepository extends Repository
{
    protected $defaultOrderings = [
        'domain' => QueryInterface::ORDER_DESCENDING,
    ];

    protected DataMapper $dataMapper;

    public function injectDataMapper(DataMapper $dataMapper): void
    {
        $this->dataMapper = $dataMapper;
    }

    public function initializeObject(): void
    {
        /** @var \TYPO3\CMS\Extbase\Persistence\Generic\Typo3QuerySettings $querySettings */
        $querySettings = GeneralUtility::makeInstance(Typo3QuerySettings::class);
        $querySettings->setRespectStoragePage(false);

        $this->setDefaultQuerySettings($querySettings);
    }

    /**
     * Exact domain and language. The settings form uses this lookup, so a missing
     * translation stays missing and is not replaced by the default language record.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function findByDomain(
        string $domain,
        bool $returnDefaultIfNotFound = false,
        ?int $sysLanguageUid = null
    ): ?Configuration {
        $languageUid = $sysLanguageUid ?? 0;
        $configuration = $this->findBestByDomainAndLanguage($domain, $languageUid);

        if (
            !$configuration instanceof Configuration
            && $returnDefaultIfNotFound
            && Configuration::DEFAULT_DOMAIN !== $domain
        ) {
            return $this->findBestByDomainAndLanguage(Configuration::DEFAULT_DOMAIN, $languageUid);
        }

        return $configuration;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function findByDomainTranslation(
        string $domain,
        bool $returnDefaultIfNotFound = false,
        ?int $sysLanguageUid = null
    ): ?Configuration {
        return $this->findByDomain($domain, $returnDefaultIfNotFound, $sysLanguageUid);
    }

    /**
     * Configuration used for frontend and preview output.
     *
     * Prefers a domain row that actually has content, then the same domain in the
     * default language. The standard configuration is only used when the domain
     * has no row, or to fill empty fields when merging was requested.
     *
     * @throws \Doctrine\DBAL\Exception
     */
    public function findEffectiveByDomain(string $domain, int $sysLanguageUid): ?Configuration
    {
        $configuration = $this->findDomainConfiguration($domain, $sysLanguageUid);

        if (!$configuration instanceof Configuration && Configuration::DEFAULT_DOMAIN !== $domain) {
            $configuration = $this->findDomainConfiguration(Configuration::DEFAULT_DOMAIN, $sysLanguageUid);
        }

        if (!$configuration instanceof Configuration) {
            return null;
        }

        if ($configuration->isMergeWithDefault() && Configuration::DEFAULT_DOMAIN !== $configuration->getDomain()) {
            // Keep the persisted row unchanged; only the rendered copy receives standard values.
            $configuration = clone $configuration;
            $this->mergeConfigurationWithDefault($configuration, $sysLanguageUid);
        }

        return $configuration;
    }

    protected function mapRawConfiguration(array $record): ?Configuration
    {
        $records = $this->dataMapper->map(Configuration::class, [$record]);

        if (count($records) > 0) {
            /** @var \Mindshape\MindshapeSeo\Domain\Model\Configuration $configuration */
            $configuration = array_shift($records);
        } else {
            $configuration = null;
        }

        return $configuration;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     * @throws \TYPO3\CMS\Extbase\Persistence\Exception\IllegalObjectTypeException
     */
    public function save(Configuration $configuration, int $languageUid = 0): void
    {
        $configuration->_setProperty(AbstractDomainObject::PROPERTY_LANGUAGE_UID, $languageUid);

        if ($configuration->_isNew()) {
            $this->add($configuration);
        } else {
            try {
                $this->update($configuration);
            } catch (UnknownObjectException|IllegalObjectTypeException) {
                // should be prevented due to argument forced type above
            }
        }

        if ($languageUid > 0) {
            // Inserts omit sys_language_uid once it is already set on the object,
            // so the selected language is written after the row exists.
            $this->persistenceManager->persistAll();

            if (null !== $configuration->getUid()) {
                DatabaseUtility::databaseConnection()->update(
                    Configuration::TABLE,
                    ['sys_language_uid' => $languageUid],
                    ['uid' => (int) $configuration->getUid()]
                );
            }
        }
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    public function mergeConfigurationWithDefault(Configuration $configuration, int $sysLanguageUid = 0): void
    {
        if (Configuration::DEFAULT_DOMAIN === $configuration->getDomain() || !$configuration->isMergeWithDefault()) {
            return;
        }

        $defaultConfiguration = $this->findDomainConfiguration(Configuration::DEFAULT_DOMAIN, $sysLanguageUid);

        if (!$defaultConfiguration instanceof Configuration || $defaultConfiguration === $configuration) {
            return;
        }

        $configuration->mergeConfiguration($defaultConfiguration);
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    private function findDomainConfiguration(string $domain, int $sysLanguageUid): ?Configuration
    {
        $configuration = $this->findBestByDomainAndLanguage($domain, max(0, $sysLanguageUid));

        if ($sysLanguageUid > 0 && (!$configuration instanceof Configuration || !$configuration->hasContent())) {
            $defaultLanguageConfiguration = $this->findBestByDomainAndLanguage($domain, 0);

            if (
                $defaultLanguageConfiguration instanceof Configuration
                && (!$configuration instanceof Configuration || $defaultLanguageConfiguration->hasContent())
            ) {
                return $defaultLanguageConfiguration;
            }
        }

        return $configuration;
    }

    /**
     * @return list<Configuration>
     * @throws \Doctrine\DBAL\Exception
     */
    private function findRowsByDomainAndLanguage(string $domain, int $sysLanguageUid): array
    {
        $queryBuilder = DatabaseUtility::queryBuilder();
        $queryBuilder->getRestrictions()->removeAll();
        $queryBuilder->getRestrictions()->add(GeneralUtility::makeInstance(DeletedRestriction::class));

        $languageConstraint = $sysLanguageUid > 0
            ? $queryBuilder->expr()->eq(
                'sys_language_uid',
                $queryBuilder->createNamedParameter($sysLanguageUid, ParameterType::INTEGER)
            )
            : $queryBuilder->expr()->in(
                'sys_language_uid',
                $queryBuilder->createNamedParameter([0, -1], ArrayParameterType::INTEGER)
            );

        $rows = $queryBuilder
            ->select('*')
            ->from(Configuration::TABLE)
            ->where(
                $queryBuilder->expr()->eq(
                    'domain',
                    $queryBuilder->createNamedParameter($domain)
                ),
                $languageConstraint
            )
            ->orderBy('uid', 'ASC')
            ->executeQuery()
            ->fetchAllAssociative();

        $configurations = [];

        foreach ($rows as $row) {
            $configuration = $this->mapRawConfiguration($row);

            if ($configuration instanceof Configuration) {
                $configurations[] = $configuration;
            }
        }

        return $configurations;
    }

    /**
     * @throws \Doctrine\DBAL\Exception
     */
    private function findBestByDomainAndLanguage(string $domain, int $sysLanguageUid): ?Configuration
    {
        $configurations = $this->findRowsByDomainAndLanguage($domain, $sysLanguageUid);

        foreach ($configurations as $configuration) {
            if ($configuration->hasContent()) {
                return $configuration;
            }
        }

        return $configurations[0] ?? null;
    }
}
