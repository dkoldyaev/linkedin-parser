import {
  Badge,
  Button,
  Icon,
  ModalHeader,
  ModalHeaderMeta,
  type TabItem,
  Tabs,
  Text,
} from '@blueprint/ui-kit';
import { Ban, Database, ExternalLink, FileText, Shield } from 'lucide-react';
import { Dispatch, SetStateAction, useMemo } from 'react';
import { LocationBadge } from '../common/LocationBadge';
import { resolveCompatScoreTone } from './vacancyModalHelpers';
import { SalaryBadge } from '../common/SalaryBadge';
import { useIsMobile } from '../../utils/useIsMobile';
import { useTranslation } from '../../i18n/I18nContext';
import { Vacancy } from '../../types/models';
import { WorkplaceBadge } from '../common/WorkplaceBadge';

export interface VacancyModalHeaderProps {
  title: string;
  companyName?: string;
  link?: string;
  location?: string;
  source?: string;
  workplaceType?: Vacancy['workplace_type'];
  onRefresh: () => void;
  refreshing?: boolean;
  salaryMin: Vacancy['salary_min'];
  salaryMax: Vacancy['salary_max'];
  salaryCurrency?: Vacancy['salary_currency'];
  salaryPeriod?: Vacancy['salary_period'];
  isClosed?: Vacancy['is_closed'];
  activeTab: string;
  onTabChange: Dispatch<SetStateAction<string>>;
  matchScore?: Vacancy['calculated_score'];
}

export function VacancyModalHeader({
  title,
  companyName,
  link,
  // onRefresh,
  // refreshing,
  source,
  location,
  workplaceType,
  salaryMax,
  salaryMin,
  salaryCurrency,
  salaryPeriod,
  isClosed,
  activeTab,
  onTabChange,
  matchScore,
}: VacancyModalHeaderProps) {
  const { t } = useTranslation();
  const isMobile = useIsMobile();

  const tabItems = useMemo<TabItem[]>(
    () => [
      {
        value: 'details',
        label: !isMobile ? t('vacancyModal.tab_details') : undefined,
        ariaLabel: t('vacancyModal.tab_details'),
        icon: <Icon icon={FileText} size="xs" />,
      },
      {
        value: 'compatibility',
        label: !isMobile ? t('vacancyModal.tab_cv_compatibility') : undefined,
        ariaLabel: t('vacancyModal.tab_cv_compatibility'),
        icon: <Icon icon={Shield} size="xs" />,
        accessory: matchScore && (
          <Badge size="xs" tone={resolveCompatScoreTone(matchScore)}>
            {matchScore}%
          </Badge>
        ),
      },
      {
        value: 'raw_data',
        label: !isMobile ? t('vacancyModal.tab_raw_data') : undefined,
        ariaLabel: t('vacancyModal.tab_raw_data'),
        icon: <Icon icon={Database} size="xs" />,
        align: 'right',
      },
    ],
    [isMobile],
  );

  return (
    <ModalHeader
      title={title}
      description={source}
      actions={
        <>
          {/* <Button
            variant="secondary"
            loading={refreshing}
            startIcon={<Icon icon={RefreshCw} />}
            onClick={onRefresh}
          /> */}
          <Button
            variant="secondary"
            startIcon={<Icon icon={ExternalLink} />}
            onClick={() => window.open(link, '_blank')}
          >
            {isMobile ? '' : companyName || source}
          </Button>
        </>
      }
      meta={
        <ModalHeaderMeta>
          <LocationBadge location={location} />
          <WorkplaceBadge workplaceType={workplaceType} />
          <SalaryBadge
            min={salaryMin}
            max={salaryMax}
            period={salaryPeriod}
            currency={salaryCurrency}
          />
          {isClosed && (
            <Text
              variant="caption"
              size="xs"
              tone="danger"
              startIcon={<Icon icon={Ban} size="xs" />}
            >
              {t('kanban.closed')}
            </Text>
          )}
        </ModalHeaderMeta>
      }
      tabs={<Tabs value={activeTab} onValueChange={onTabChange} items={tabItems} />}
    />
  );
}
