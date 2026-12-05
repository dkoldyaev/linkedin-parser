import {
  AlertBanner,
  Button,
  Flex,
  Form,
  FormField,
  Input,
  Label,
  ModalBody,
  ModalFooter,
  Section,
  Textarea,
} from '@blueprint/ui-kit';
import React from 'react';
import { useTranslation } from '../../i18n/I18nContext';
import { SectionStack } from '../common/SectionStack';
import { TitledSection } from '../common/TitledSection';

const FORM_STYLE: React.CSSProperties = {
  display: 'flex',
  flexDirection: 'column',
  flex: 1,
  minHeight: 0,
};

export interface BatchImportFormViewProps {
  urlsText: string;
  onUrlsChange: (val: string) => void;
  tagsInput: string;
  onTagsChange: (val: string) => void;
  loading: boolean;
  error: string | null;
  onCancel: () => void;
  onSubmit: (e: React.FormEvent) => void;
}

export default function BatchImportFormView({
  urlsText,
  onUrlsChange,
  tagsInput,
  onTagsChange,
  loading,
  error,
  onCancel,
  onSubmit,
}: BatchImportFormViewProps): React.ReactElement {
  const { t } = useTranslation();
  const isSubmitDisabled = loading || !urlsText.trim();

  return (
    <form onSubmit={onSubmit} style={FORM_STYLE}>
      <ModalBody>
        <Form errorMessage={error}>
          <SectionStack>
            <TitledSection title={<Label required>{t('batchModal.urls_label')}</Label>}>
            <FormField
              hint={t('batchModal.urls_hint')}
              required
              disabled={loading}
            >
              {(a11yProps) => (
                <Textarea
                  {...a11yProps}
                  value={urlsText}
                  onChange={(e) => onUrlsChange(e.target.value)}
                  placeholder={t('batchModal.urls_placeholder')}
                  rows={6}
                  autoFocus
                />
              )}
            </FormField>
            </TitledSection>
            <TitledSection title={<Label>{t('batchModal.tags_label')}</Label>}>
              <FormField
                hint={t('batchModal.tags_hint')}
                disabled={loading}
              >
                {(a11yProps) => (
                  <Input
                    {...a11yProps}
                    type="text"
                    value={tagsInput}
                    onChange={(e) => onTagsChange(e.target.value)}
                    placeholder={t('batchModal.tags_placeholder')}
                  />
                )}
              </FormField>
            </TitledSection>
          </SectionStack>
        </Form>
      </ModalBody>

      <ModalFooter justify="end">
        <ModalFooter.Actions>
          <Button variant="secondary" onClick={onCancel} disabled={loading}>
            {t('batchModal.cancel_btn')}
          </Button>
          <Button type="submit" variant="primary" disabled={isSubmitDisabled} loading={loading}>
            {t('batchModal.submit_btn')}
          </Button>
        </ModalFooter.Actions>
      </ModalFooter>
    </form>
  );
}
