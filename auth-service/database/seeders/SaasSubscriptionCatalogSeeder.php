<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 2 - Expanded Verified SaaS Provider Catalog Seeder
 */

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SaasSubscriptionCatalogSeeder extends Seeder
{
    /**
     * Seed verified SaaS providers with domains, categories, and cancellation portal URLs.
     */
    public function run(): void
    {
        $now = now();

        $providers = [
            // Communication & Video
            ['Slack', 'slack.com', 'Communication', 'https://slack.com/help/articles/218915077'],
            ['Zoom', 'zoom.us', 'Communication', 'https://support.zoom.com/hc/en/article?id=zm_kb&sysparm_article=KB0064310'],
            ['Loom', 'loom.com', 'Communication', 'https://support.loom.com/hc/en-us/articles/360002208317'],
            ['Discord Nitro', 'discord.com', 'Communication', 'https://support.discord.com/hc/en-us/articles/360017693772'],
            ['Twilio', 'twilio.com', 'Communication', 'https://help.twilio.com/articles/223136387'],
            ['Intercom', 'intercom.com', 'Communication', 'https://www.intercom.com/help/en/articles/2821928'],
            ['Zendesk', 'zendesk.com', 'Communication', 'https://support.zendesk.com/hc/en-us/articles/4408882356122'],
            ['Freshdesk', 'freshdesk.com', 'Communication', 'https://support.freshdesk.com/support/solutions/articles/228941'],
            // Productivity & Docs
            ['Google Workspace', 'workspace.google.com', 'Productivity', 'https://support.google.com/a/answer/1257646'],
            ['Microsoft 365', 'microsoft.com', 'Productivity', 'https://learn.microsoft.com/en-us/microsoft-365/commerce/subscriptions/cancel-your-subscription'],
            ['Notion', 'notion.so', 'Productivity', 'https://www.notion.so/help/billing-and-payment'],
            ['Asana', 'asana.com', 'Productivity', 'https://help.asana.com/hc/en-us/articles/14138789861147'],
            ['Monday.com', 'monday.com', 'Productivity', 'https://support.monday.com/hc/en-us/articles/115005318429'],
            ['ClickUp', 'clickup.com', 'Productivity', 'https://help.clickup.com/hc/en-us/articles/6328067258519'],
            ['Trello', 'trello.com', 'Productivity', 'https://support.atlassian.com/trello/docs/canceling-trello-subscriptions/'],
            ['Airtable', 'airtable.com', 'Productivity', 'https://support.airtable.com/docs/canceling-a-paid-airtable-plan'],
            ['Miro', 'miro.com', 'Productivity', 'https://help.miro.com/hc/en-us/articles/360017730833'],
            ['Dropbox', 'dropbox.com', 'Productivity', 'https://help.dropbox.com/plans/downgrade-dropbox-plus-professional'],
            ['DocuSign', 'docusign.com', 'Productivity', 'https://support.docusign.com/s/articles/How-do-I-cancel-my-DocuSign-account'],
            ['Grammarly', 'grammarly.com', 'Productivity', 'https://support.grammarly.com/hc/en-us/articles/115000090032'],
            // Engineering & DevOps
            ['GitHub', 'github.com', 'Engineering', 'https://docs.github.com/en/billing/managing-your-github-billing-settings/downgrading-your-github-subscription'],
            ['GitLab', 'gitlab.com', 'Engineering', 'https://docs.gitlab.com/ee/subscriptions/#cancel-a-subscription'],
            ['Linear', 'linear.app', 'Engineering', 'https://linear.app/docs/billing'],
            ['Atlassian Jira', 'atlassian.com', 'Engineering', 'https://support.atlassian.com/subscriptions-and-billing/'],
            ['Sentry', 'sentry.io', 'Engineering', 'https://docs.sentry.io/organization/billing/'],
            ['Datadog', 'datadoghq.com', 'Engineering', 'https://docs.datadoghq.com/account_management/billing/'],
            ['Postman', 'postman.com', 'Engineering', 'https://learning.postman.com/docs/administration/billing/'],
            ['Docker Hub', 'docker.com', 'Engineering', 'https://docs.docker.com/billing/'],
            ['JetBrains', 'jetbrains.com', 'Engineering', 'https://sales.jetbrains.com/hc/en-gb/articles/207240975'],
            ['Cursor', 'cursor.com', 'Engineering', 'https://www.cursor.com/settings'],
            ['OpenAI API / Team', 'openai.com', 'Engineering', 'https://help.openai.com/en/articles/7232927'],
            ['Anthropic Claude', 'anthropic.com', 'Engineering', 'https://support.anthropic.com/'],
            ['CircleCI', 'circleci.com', 'Engineering', 'https://circleci.com/docs/plan-overview/'],
            ['Grafana Cloud', 'grafana.com', 'Engineering', 'https://grafana.com/docs/grafana-cloud/account-management/billing/'],
            // Cloud & Hosting
            ['Amazon Web Services', 'aws.amazon.com', 'Cloud & Hosting', 'https://docs.aws.amazon.com/accounts/latest/reference/manage-acct-closing.html'],
            ['Google Cloud', 'cloud.google.com', 'Cloud & Hosting', 'https://cloud.google.com/billing/docs/how-to/modify-project'],
            ['Cloudflare', 'cloudflare.com', 'Cloud & Hosting', 'https://developers.cloudflare.com/fundamentals/subscriptions-and-billing/cancel-subscription/'],
            ['Vercel', 'vercel.com', 'Cloud & Hosting', 'https://vercel.com/docs/accounts/plans/pro#downgrading'],
            ['DigitalOcean', 'digitalocean.com', 'Cloud & Hosting', 'https://docs.digitalocean.com/products/billing/cancel-account/'],
            ['Netlify', 'netlify.com', 'Cloud & Hosting', 'https://docs.netlify.com/accounts-and-billing/billing-faq/'],
            ['Supabase', 'supabase.com', 'Cloud & Hosting', 'https://supabase.com/docs/guides/platform/billing-on-supabase'],
            ['MongoDB Atlas', 'mongodb.com', 'Cloud & Hosting', 'https://www.mongodb.com/docs/atlas/billing/'],
            // Design & Creative
            ['Figma', 'figma.com', 'Design', 'https://help.figma.com/hc/en-us/articles/360040328273'],
            ['Adobe Creative Cloud', 'adobe.com', 'Design', 'https://helpx.adobe.com/manage-account/using/cancel-subscription.html'],
            ['Canva', 'canva.com', 'Design', 'https://www.canva.com/help/cancel-or-pause-plan/'],
            ['Sketch', 'sketch.com', 'Design', 'https://www.sketch.com/docs/billing/'],
            ['Framer', 'framer.com', 'Design', 'https://www.framer.com/academy/lessons/billing'],
            ['Webflow', 'webflow.com', 'Design', 'https://university.webflow.com/lesson/cancel-your-site-or-workspace-plan'],
            // CRM & Marketing
            ['HubSpot', 'hubspot.com', 'CRM & Marketing', 'https://knowledge.hubspot.com/account/cancel-your-hubspot-subscription'],
            ['Salesforce', 'salesforce.com', 'CRM & Marketing', 'https://help.salesforce.com/'],
            ['Mailchimp', 'mailchimp.com', 'CRM & Marketing', 'https://mailchimp.com/help/pause-or-delete-your-account/'],
            ['SendGrid', 'sendgrid.com', 'CRM & Marketing', 'https://docs.sendgrid.com/ui/account-and-settings/billing'],
            ['Resend', 'resend.com', 'CRM & Marketing', 'https://resend.com/docs/dashboard/billing'],
            ['Semrush', 'semrush.com', 'CRM & Marketing', 'https://www.semrush.com/kb/995-how-to-cancel-subscription'],
            ['Ahrefs', 'ahrefs.com', 'CRM & Marketing', 'https://help.ahrefs.com/en/articles/1409405'],
            ['Buffer', 'buffer.com', 'CRM & Marketing', 'https://support.buffer.com/article/552-cancelling-your-plan'],
            // Security & Identity
            ['1Password', '1password.com', 'Security', 'https://support.1password.com/manage-subscription/'],
            ['Bitwarden', 'bitwarden.com', 'Security', 'https://bitwarden.com/help/cancel-subscription/'],
            ['Okta', 'okta.com', 'Security', 'https://support.okta.com/'],
            ['Snyk', 'snyk.io', 'Security', 'https://docs.snyk.io/snyk-admin/snyk-plans'],
            ['NordLayer', 'nordlayer.com', 'Security', 'https://support.nordlayer.com/'],
            // Finance & Accounting
            ['QuickBooks', 'quickbooks.intuit.com', 'Finance', 'https://quickbooks.intuit.com/learn-support/en-us/help-article/manage-subscriptions/cancel-quickbooks-online-subscription/'],
            ['Xero', 'xero.com', 'Finance', 'https://central.xero.com/s/article/Cancel-a-subscription'],
            ['Stripe Billing', 'stripe.com', 'Finance', 'https://support.stripe.com/'],
            ['Wise Business', 'wise.com', 'Finance', 'https://wise.com/help/'],
        ];

        foreach ($providers as [$name, $domain, $category, $cancelUrl]) {
            DB::table('saas_subscription_catalog')->updateOrInsert(
                ['domain' => $domain],
                [
                    'name' => $name,
                    'logo_url' => 'https://www.google.com/s2/favicons?domain='.urlencode($domain).'&sz=128',
                    'category' => $category,
                    'cancellation_url' => $cancelUrl,
                    'default_interval' => 'monthly',
                    'is_verified' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
        }
    }
}
