import { useEffect } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { zodResolver } from '@hookform/resolvers/zod';
import { Controller, useForm, type FieldPath } from 'react-hook-form';
import { z } from 'zod';
import { toast } from 'sonner';
import { showSaveWarnings } from '@/lib/saveWarnings';
import { Target, ArrowLeft } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
  Select,
  SelectContent,
  SelectItem,
  SelectTrigger,
  SelectValue,
} from '@/components/ui/select';
import { Switch } from '@/components/ui/switch';
import {
  useCallTrackingCampaign,
  useCreateCallTrackingCampaign,
  useUpdateCallTrackingCampaign,
} from '@/hooks/useCallTrackingCampaigns';
import type { CampaignFormData } from '@/services/callTrackingCampaignsApi';

const schema = z.object({
  name: z.string().min(1, 'Name is required'),
  source: z.string().optional(),
  medium: z.string().optional(),
  destination_type: z.enum(['forward', 'extension', 'ring_group', 'unavailable']),
  destination_config: z.object({
    forward_to: z.string().optional(),
    extension_id: z.number().optional(),
    ring_group_id: z.number().optional(),
  }),
  conversion_rule: z.object({
    min_answered_duration_seconds: z.number().min(0).optional(),
    requires_answered_disposition: z.boolean().optional(),
    conversion_value: z.number().min(0).optional(),
  }),
  google_ads_upload_enabled: z.boolean().default(false),
  meta_upload_enabled: z.boolean().default(false),
});

type FormData = z.infer<typeof schema>;

const DEFAULT_VALUES: FormData = {
  name: '',
  source: '',
  medium: '',
  destination_type: 'forward',
  destination_config: { forward_to: '' },
  conversion_rule: {
    min_answered_duration_seconds: 30,
    requires_answered_disposition: true,
    conversion_value: undefined,
  },
  google_ads_upload_enabled: false,
  meta_upload_enabled: false,
};

// On edit, keep the campaign's stored description and status (the form has no fields for them).
const toPayload = (data: FormData, existing?: { description?: string | null; status?: string }): CampaignFormData => ({
  name: data.name,
  source: data.source || null,
  medium: data.medium || null,
  description: existing?.description ?? null,
  status: (existing?.status ?? 'active') as CampaignFormData['status'],
  destination_type: data.destination_type,
  destination_config: data.destination_config,
  conversion_rule: {
    min_answered_duration_seconds: data.conversion_rule.min_answered_duration_seconds,
    requires_answered_disposition: data.conversion_rule.requires_answered_disposition,
    conversion_value: data.conversion_rule.conversion_value ?? null,
  },
  google_ads_upload_enabled: data.google_ads_upload_enabled,
  meta_upload_enabled: data.meta_upload_enabled,
});

export default function CallTrackingCampaignForm() {
  const { id } = useParams<{ id?: string }>();
  const navigate = useNavigate();
  const isEdit = Boolean(id);

  const { data: campaign, isLoading } = useCallTrackingCampaign(id);
  const createMutation = useCreateCallTrackingCampaign();
  const updateMutation = useUpdateCallTrackingCampaign();

  const form = useForm<z.input<typeof schema>, unknown, FormData>({
    resolver: zodResolver(schema),
    defaultValues: DEFAULT_VALUES,
  });

  useEffect(() => {
    if (campaign) {
      form.reset({
        name: campaign.name,
        source: campaign.source ?? '',
        medium: campaign.medium ?? '',
        destination_type: campaign.destination_type as FormData['destination_type'],
        destination_config: (campaign.destination_config as FormData['destination_config']) || {},
        conversion_rule: {
          min_answered_duration_seconds:
            campaign.conversion_rule?.min_answered_duration_seconds ?? 30,
          requires_answered_disposition:
            campaign.conversion_rule?.requires_answered_disposition ?? true,
          conversion_value: campaign.conversion_rule?.conversion_value ?? undefined,
        },
        google_ads_upload_enabled: campaign.google_ads_upload_enabled,
        meta_upload_enabled: campaign.meta_upload_enabled,
      });
    }
  }, [campaign, form]);

  const destinationType = form.watch('destination_type');

  const onSubmit = async (data: FormData) => {
    try {
      const payload = toPayload(data, isEdit ? campaign : undefined);

      if (isEdit) {
        const response = await updateMutation.mutateAsync({ id: id!, data: payload });
        toast.success('Campaign updated successfully');
        showSaveWarnings(response.warnings);
      } else {
        const response = await createMutation.mutateAsync(payload);
        toast.success('Campaign created successfully');
        showSaveWarnings(response.warnings);
      }
      navigate('/ui/call-tracking/campaigns');
    } catch (err) {
      toast.error((err as Error)?.message || 'Failed to save campaign');
    }
  };

  function FieldError({ name }: { name: FieldPath<FormData> }) {
    const { error } = form.getFieldState(name, form.formState);
    if (!error) return null;
    return <p className="text-sm text-red-600">{error.message?.toString()}</p>;
  }

  if (isEdit && isLoading) {
    return (
      <div className="space-y-6">
        <p className="text-muted-foreground">Loading campaign...</p>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      {/* Header */}
      <div className="flex justify-between items-start">
        <div>
          <div className="flex items-center gap-3">
            <Button
              variant="outline"
              size="icon"
              onClick={() => navigate('/ui/call-tracking/campaigns')}
            >
              <ArrowLeft className="h-4 w-4" />
            </Button>
            <div>
              <div className="flex items-center gap-3">
                <h1 className="text-3xl font-bold flex items-center gap-2">
                  <Target className="h-8 w-8" />
                  {isEdit ? 'Edit Campaign' : 'New Campaign'}
                </h1>
              </div>
              <div className="flex items-center gap-2 mt-2 text-sm text-muted-foreground">
                <span>Dashboard</span>
                <span>/</span>
                <span className="text-foreground">{isEdit ? 'Edit Campaign' : 'New Campaign'}</span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <form onSubmit={form.handleSubmit(onSubmit)} className="space-y-6">
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <Card className="h-full">
            <CardHeader>
              <CardTitle>Basic Information</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid grid-cols-1 gap-2">
                <Label htmlFor="name">Name</Label>
                <Input id="name" {...form.register('name')} />
                <FieldError name="name" />
              </div>

              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="space-y-2">
                  <Label htmlFor="source">Source</Label>
                  <Input id="source" {...form.register('source')} placeholder="e.g. google" />
                  <FieldError name="source" />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="medium">Medium</Label>
                  <Input id="medium" {...form.register('medium')} placeholder="e.g. cpc" />
                  <FieldError name="medium" />
                </div>
              </div>
            </CardContent>
          </Card>

          <Card className="h-full">
            <CardHeader>
              <CardTitle>Destination</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="space-y-2">
                <Label htmlFor="destination_type">Destination Type</Label>
                <Controller
                  name="destination_type"
                  control={form.control}
                  render={({ field }) => (
                    <Select
                      value={field.value}
                      onValueChange={(value) => {
                        field.onChange(value as FormData['destination_type']);
                        form.setValue(
                          'destination_config',
                          value === 'forward'
                            ? { forward_to: '' }
                            : value === 'extension'
                            ? { extension_id: undefined }
                            : { ring_group_id: undefined }
                        );
                      }}
                    >
                      <SelectTrigger id="destination_type">
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectItem value="forward">Forward to Number</SelectItem>
                        <SelectItem value="extension">Extension</SelectItem>
                        <SelectItem value="ring_group">Ring Group</SelectItem>
                        {(field.value as string) === 'unavailable' ? (
                          <SelectItem value="unavailable" disabled>Destination unavailable</SelectItem>
                        ) : isEdit && (
                          <SelectItem value="unavailable">Disconnect</SelectItem>
                        )}
                      </SelectContent>
                    </Select>
                  )}
                />
                <FieldError name="destination_type" />
              </div>

              {destinationType === 'forward' && (
                <div className="space-y-2">
                  <Label htmlFor="forward_to">Forward To</Label>
                  <Input
                    id="forward_to"
                    {...form.register('destination_config.forward_to')}
                    placeholder="+14155551234"
                  />
                  <FieldError name="destination_config.forward_to" />
                </div>
              )}

              {destinationType === 'extension' && (
                <div className="space-y-2">
                  <Label htmlFor="extension_id">Extension ID</Label>
                  <Input
                    id="extension_id"
                    type="number"
                    {...form.register('destination_config.extension_id', {
                      setValueAs: (v) =>
                        v === '' || Number.isNaN(Number(v)) ? undefined : Number(v),
                    })}
                  />
                  <FieldError name="destination_config.extension_id" />
                </div>
              )}

              {destinationType === 'ring_group' && (
                <div className="space-y-2">
                  <Label htmlFor="ring_group_id">Ring Group ID</Label>
                  <Input
                    id="ring_group_id"
                    type="number"
                    {...form.register('destination_config.ring_group_id', {
                      setValueAs: (v) =>
                        v === '' || Number.isNaN(Number(v)) ? undefined : Number(v),
                    })}
                  />
                  <FieldError name="destination_config.ring_group_id" />
                </div>
              )}
            </CardContent>
          </Card>
        </div>

        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 items-start">
          <Card>
            <CardHeader>
              <CardTitle>Ad-Platform Uploads</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="flex items-center justify-between">
                <div className="space-y-0.5">
                  <Label htmlFor="google_ads_upload_enabled">Google Ads</Label>
                  <p className="text-sm text-muted-foreground">Upload converted calls to Google Ads.</p>
                </div>
                <Controller
                  name="google_ads_upload_enabled"
                  control={form.control}
                  render={({ field }) => (
                    <Switch
                      id="google_ads_upload_enabled"
                      checked={field.value}
                      onCheckedChange={field.onChange}
                    />
                  )}
                />
              </div>
              <FieldError name="google_ads_upload_enabled" />
              <div className="flex items-center justify-between">
                <div className="space-y-0.5">
                  <Label htmlFor="meta_upload_enabled">Meta Conversions</Label>
                  <p className="text-sm text-muted-foreground">Send offline conversions to Meta.</p>
                </div>
                <Controller
                  name="meta_upload_enabled"
                  control={form.control}
                  render={({ field }) => (
                    <Switch
                      id="meta_upload_enabled"
                      checked={field.value}
                      onCheckedChange={field.onChange}
                    />
                  )}
                />
              </div>
              <FieldError name="meta_upload_enabled" />
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle>Conversion Rules</CardTitle>
            </CardHeader>
            <CardContent className="space-y-4">
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div className="space-y-2">
                  <Label htmlFor="min_answered_duration">Min Answered Duration (seconds)</Label>
                  <Input
                    id="min_answered_duration"
                    type="number"
                    {...form.register('conversion_rule.min_answered_duration_seconds', {
                      setValueAs: (v) =>
                        v === '' || Number.isNaN(Number(v)) ? undefined : Number(v),
                    })}
                  />
                  <FieldError name="conversion_rule.min_answered_duration_seconds" />
                </div>
                <div className="space-y-2">
                  <Label htmlFor="conversion_value">Conversion Value</Label>
                  <Input
                    id="conversion_value"
                    type="number"
                    step="0.01"
                    {...form.register('conversion_rule.conversion_value', {
                      setValueAs: (v) =>
                        v === '' || Number.isNaN(Number(v)) ? undefined : Number(v),
                    })}
                  />
                  <FieldError name="conversion_rule.conversion_value" />
                </div>
              </div>
              <div className="flex items-center gap-2">
                <Controller
                  name="conversion_rule.requires_answered_disposition"
                  control={form.control}
                  render={({ field }) => (
                    <Switch
                      id="requires_answered_disposition"
                      checked={field.value}
                      onCheckedChange={field.onChange}
                    />
                  )}
                />
                <Label htmlFor="requires_answered_disposition">Require answered disposition</Label>
              </div>
              <FieldError name="conversion_rule.requires_answered_disposition" />
            </CardContent>
          </Card>
        </div>

        <div className="flex gap-2">
          <Button type="submit" disabled={createMutation.isPending || updateMutation.isPending}>
            {isEdit ? 'Update Campaign' : 'Create Campaign'}
          </Button>
          <Button type="button" variant="outline" onClick={() => navigate('/ui/call-tracking/campaigns')}>
            Cancel
          </Button>
        </div>
      </form>
    </div>
  );
}
