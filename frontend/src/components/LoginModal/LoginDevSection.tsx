import { ArrowRight, Sparkles } from 'lucide-react';
import { Button, Form, FormField, Icon, Input } from '@blueprint/ui-kit';
import React from 'react';
import { TitledSection } from '../common/TitledSection';
import { useTranslation } from '../../i18n/I18nContext';

export interface LoginDevSectionProps {
  devMode: boolean;
  devCaption: string;
  devBtnLabel: string;
  loading: boolean;
  devName: string;
  onDevNameChange: (val: string) => void;
  devEmail: string;
  onDevEmailChange: (val: string) => void;
  onSubmit: (e: React.FormEvent) => void;
}

const ARROW_RIGHT_ICON = <Icon icon={ArrowRight} size="xs" />;

export default function LoginDevSection({
  devMode,
  devCaption,
  devBtnLabel,
  loading,
  devName,
  onDevNameChange,
  devEmail,
  onDevEmailChange,
  onSubmit,
}: LoginDevSectionProps): React.ReactElement | null {
  const { t } = useTranslation();
  if (!devMode) return null;

  return (
    <TitledSection title={devCaption} icon={Sparkles}>
      <Form
        onSubmit={onSubmit}
        footer={
          <Button
            type="submit"
            variant="primary"
            size="md"
            fullWidth
            disabled={loading}
            endIcon={ARROW_RIGHT_ICON}
          >
            {devBtnLabel}
          </Button>
        }
      >
        <FormField label={t('auth.name_label')} required>
          {(a11yProps) => (
            <Input
              {...a11yProps}
              value={devName}
              onChange={(e) => onDevNameChange(e.target.value)}
              placeholder={t('auth.dev_name_placeholder')}
              required
            />
          )}
        </FormField>
        <FormField label={t('auth.email_label')} required>
          {(a11yProps) => (
            <Input
              {...a11yProps}
              type="email"
              value={devEmail}
              onChange={(e) => onDevEmailChange(e.target.value)}
              placeholder="Email"
              required
            />
          )}
        </FormField>
      </Form>
    </TitledSection>
  );
}
