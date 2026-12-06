#!/usr/bin/env node

import fs from 'node:fs';
import path from 'node:path';
import https from 'node:https';
import crypto from 'node:crypto';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const ROOT_DIR = path.resolve(__dirname, '..');
const ENV_FILE_PATH = path.join(ROOT_DIR, '.env');

// 1. Parse CLI arguments
const args = process.argv.slice(2);

function getArgValue(flag) {
  const idx = args.indexOf(flag);
  if (idx !== -1 && idx + 1 < args.length) {
    return args[idx + 1];
  }
  const prefixArg = args.find((a) => a.startsWith(`${flag}=`));
  if (prefixArg) {
    return prefixArg.slice(flag.length + 1);
  }
  return null;
}

if (args.includes('--help') || args.includes('-h')) {
  console.log(`
Usage:
  npm run dokploy:deploy -- [environment-name] [options]
  node scripts/create-dokploy-env.mjs [environment-name] [options]

Options:
  --branch <name>          Git branch to deploy (default: current git branch)
  --app-name <name>        Compose application name in Dokploy (default: app)
  --reset-db               Reset database volumes on deploy (freshVolumes)
  --mock-data              Enable fake mock vacancies generation via Symfony mock:create (CREATE_MOCK_DATA=true)
  --mock-llm               Use mock LLM service with random delay (LLM_PROVIDER=mock)
  --admin <email>          Assign admin role via Symfony user:make_admin (default: ADMIN_EMAILS from .env or dkoldyaev@gmail.com)
  --skip-deploy            Create and configure environment without triggering deploy
  --check                  Perform HTTP check of deployed services
  --services <list>        Companion stacks to configure and deploy next to the app
                           (default: parser-api,scoring-api,telegram-bot; "none" = app only)
  -h, --help               Show help

Examples:
  npm run dokploy:deploy
  npm run dokploy:deploy -- --mock-data
  npm run dokploy:deploy -- --admin user@example.com
  npm run dokploy:deploy -- dev
  npm run dokploy:deploy -- feature-quiz --branch feature-quiz
  npm run dokploy:deploy -- feature-quiz --mock-data
  npm run dokploy:deploy -- dev --services parser-api,scoring-api

Companion stacks (one Dokploy compose each, same environment network):
  parser-api    github.com/dkoldyaev/parser-api    (branch: PARSER_API_BRANCH, default main)
  scoring-api   github.com/dkoldyaev/scoring-api   (branch: SCORING_API_BRANCH, default main)
  telegram-bot  github.com/dkoldyaev/telegram-bot  (branch: TELEGRAM_BOT_BRANCH, default main;
                needs TELEGRAM_BOT_TOKEN in .env, optional BOT_ALLOWED_USER_IDS)
RS256 key pairs linking the services are generated once and kept in the Dokploy environment env.
`);
  process.exit(0);
}

const resetDb = args.includes('--reset-db') || args.includes('--recreate-db') || args.includes('--fresh-volumes');
const enableMockData = args.includes('--mock-data') || args.includes('--mocks') || args.includes('--create-mock-data');
const enableMockLlm = args.includes('--mock-llm');
const skipDeploy = args.includes('--skip-deploy') || args.includes('--no-deploy');
const runCheck = args.includes('--check');
const customBranch = getArgValue('--branch');
const customAppName = getArgValue('--app-name') !== null ? getArgValue('--app-name') : 'app';
const customAdminArg = getArgValue('--admin');
const servicesArg = getArgValue('--services');

const positionalArgs = args.filter((a) => {
  if (a.startsWith('--')) return false;
  const prevIdx = args.indexOf(a) - 1;
  if (
    prevIdx >= 0 &&
    [
      '--branch',
      '--app-name',
      '--admin',
      '--services',
    ].includes(args[prevIdx])
  ) {
    return false;
  }
  return true;
});

// 2. Detect Git Branch
function getCurrentGitBranch() {
  try {
    const branch = execSync('git rev-parse --abbrev-ref HEAD', { cwd: ROOT_DIR, encoding: 'utf-8' }).trim();
    if (branch) return branch;
  } catch {
    // ignore
  }
  throw new Error('Unable to determine current git branch. Please specify --branch <branch-name>');
}

const gitBranch = customBranch !== null ? customBranch : getCurrentGitBranch();
const rawEnvName = positionalArgs.length > 0 ? positionalArgs[0] : gitBranch;
const envName = rawEnvName.replace(/[^a-zA-Z0-9-]/g, '-').toLowerCase();

// 3. Load .env file with optional fallback to process.env / credentials.env
function loadEnv(filePath) {
  const env = {};
  const candidateFiles = [
    '/home/developer/.config/secrets/credentials.env',
    filePath,
  ];
  for (const candidate of candidateFiles) {
    if (!fs.existsSync(candidate)) continue;
    const content = fs.readFileSync(candidate, 'utf-8');
    for (const line of content.split('\n')) {
      const trimmed = line.trim();
      if (!trimmed || trimmed.startsWith('#')) continue;
      const cleanLine = trimmed.startsWith('export ') ? trimmed.slice(7).trim() : trimmed;
      const eqIdx = cleanLine.indexOf('=');
      if (eqIdx !== -1) {
        const key = cleanLine.substring(0, eqIdx).trim();
        let val = cleanLine.substring(eqIdx + 1).trim();
        if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
          val = val.slice(1, -1);
        }
        env[key] = val;
      }
    }
  }
  return env;
}

const envVars = loadEnv(ENV_FILE_PATH);
const projectName = envVars['PROJECT_NAME'] || process.env.PROJECT_NAME || 'linkedin-parser';

function requireEnvVar(name) {
  const value = envVars[name] !== undefined && envVars[name] !== '' ? envVars[name] : process.env[name];
  if (value === undefined || value === '') {
    throw new Error(`Strict Configuration Error: Missing required environment variable "${name}"`);
  }
  return value;
}

const DOKPLOY_URL_RAW = envVars['DOKPLOY_URL'] || process.env.DOKPLOY_URL || 'https://dokploy.build.dkoldyaev.com';
const BASE_URL = `${DOKPLOY_URL_RAW.replace(/\/+$/, '')}/api`;
const API_KEY = requireEnvVar('DOKPLOY_API_KEY');

function dokployRequest(endpoint, method, body) {
  const httpMethod = method || 'GET';
  return new Promise((resolve, reject) => {
    const url = new URL(`${BASE_URL}${endpoint}`);
    const options = {
      method: httpMethod,
      hostname: url.hostname,
      port: url.port || (url.protocol === 'https:' ? 443 : 80),
      path: url.pathname + url.search,
      headers: {
        'x-api-key': API_KEY,
        'Content-Type': 'application/json',
      },
    };

    let bodyData = null;
    if (body) {
      bodyData = JSON.stringify(body);
      options.headers['Content-Length'] = Buffer.byteLength(bodyData);
    }

    const req = https.request(options, (res) => {
      let data = '';
      res.on('data', (chunk) => (data += chunk));
      res.on('end', () => {
        try {
          const json = JSON.parse(data);
          if (res.statusCode >= 400) {
            reject(new Error(`[${res.statusCode}] ${endpoint}: ${json.message || JSON.stringify(json)}`));
          } else {
            resolve(json.data !== undefined ? json.data : json);
          }
        } catch {
          if (res.statusCode >= 400) {
            reject(new Error(`[${res.statusCode}] ${endpoint}: ${data}`));
          } else {
            resolve(data);
          }
        }
      });
    });

    req.on('error', reject);
    if (bodyData) req.write(bodyData);
    req.end();
  });
}

// Companion stacks deployed next to the app compose
const SATELLITES = [
  { name: 'parser-api', repo: 'parser-api', service: 'parser-api', port: 4000, branchVar: 'PARSER_API_BRANCH' },
  { name: 'scoring-api', repo: 'scoring-api', service: 'scoring-api', port: 8000, branchVar: 'SCORING_API_BRANCH' },
  { name: 'telegram-bot', repo: 'telegram-bot', service: 'telegram-bot', port: 8080, branchVar: 'TELEGRAM_BOT_BRANCH' },
];
const selectedSatellites = (() => {
  if (servicesArg === null) return SATELLITES.map((s) => s.name);
  if (servicesArg === 'none' || servicesArg === '') return [];
  const names = servicesArg.split(',').map((s) => s.trim()).filter(Boolean);
  for (const n of names) {
    if (!SATELLITES.some((s) => s.name === n)) throw new Error(`Unknown service "${n}" in --services`);
  }
  return names;
})();

function envValue(name, fallback = '') {
  const value = envVars[name] !== undefined && envVars[name] !== '' ? envVars[name] : process.env[name];
  return value === undefined || value === '' ? fallback : value;
}

function parseEnvString(text) {
  const map = {};
  for (const line of String(text || '').split('\n')) {
    const eq = line.indexOf('=');
    if (eq > 0 && !line.trim().startsWith('#')) map[line.slice(0, eq).trim()] = line.slice(eq + 1);
  }
  return map;
}

// RSA JWKs are passed to the services as base64 JSON (format accepted by parser-api, scoring-api and the bot)
const encodeJwk = (jwk) => Buffer.from(JSON.stringify(jwk)).toString('base64');
const decodeJwk = (b64) => JSON.parse(Buffer.from(b64, 'base64').toString('utf8'));

function generatePrivateJwk(kid) {
  const { privateKey } = crypto.generateKeyPairSync('rsa', { modulusLength: 2048 });
  return encodeJwk({ ...privateKey.export({ format: 'jwk' }), kid, alg: 'RS256', use: 'sig' });
}

function publicJwkOf(privateB64) {
  const { kty, n, e, kid, alg, use } = decodeJwk(privateB64);
  return { kty, n, e, kid, alg, use };
}

const DEFAULT_BILLING_PLANS = JSON.stringify([
  { code: 'pro', title: 'Pro', scorings: 600, price: 1200, period_days: 30 },
  { code: 'max', title: 'Max', scorings: 2000, price: 2900, period_days: 30 },
]);

// 4. Generate Compose environment variables
function generateComposeEnv({ domainHost, composeAppName, pgAppName, pgUser, pgPassword, pgDbName, redisAppName, redisPassword, adminEmails, parserApiUrl, parserClientJwk, scoringApiUrl, scoringClientJwk, scoringWebhookPublicJwk, scoringLlmProvider, paymentMockSecret }) {
  const postgresUrl = `postgresql://${pgUser}:${pgPassword}@${pgAppName}:5432/${pgDbName}?serverVersion=16&charset=utf8`;
  const redisUrl = `redis://default:${redisPassword}@${redisAppName}:6379/0`;
  const fullDomain = `https://${domainHost}`;
  const createMockData = enableMockData ? 'true' : (envVars['CREATE_MOCK_DATA'] || 'false');
  const llmProvider = (enableMockLlm || enableMockData) ? 'mock' : (envVars['LLM_PROVIDER'] || 'mistral');
  const appPrefix = composeAppName || envName;
  // Service names, not container names: those can exceed the 63-char DNS label limit
  const backendInternalHost = 'app';
  const mercureInternalHost = 'mercure';

  const jwtSecret = envVars['JWT_SECRET'] || process.env.JWT_SECRET || crypto.randomBytes(36).toString('base64url');
  const mercureJwtSecret = envVars['MERCURE_JWT_SECRET'] || process.env.MERCURE_JWT_SECRET || crypto.randomBytes(36).toString('base64url');

  return [
    `APP_ENV=prod`,
    `APP_SECRET=${jwtSecret}`,
    `SERVER_NAME=:8000`,
    `APP_NAME_PREFIX=${appPrefix}`,
    `APP_URL=${fullDomain}`,
    `DEFAULT_URI=${fullDomain}`,
    `BACKEND_INTERNAL_URL=http://${backendInternalHost}:8000`,
    `DATABASE_URL=${postgresUrl}`,
    `BROKER_URL=${redisUrl}`,
    `MESSENGER_TRANSPORT_DSN=doctrine://default?auto_setup=0`,
    `PARSER_API_URL=${parserApiUrl || ''}`,
    `PARSER_CLIENT_PRIVATE_JWK=${parserClientJwk || ''}`,
    `PARSER_JWT_AUDIENCE=parser-api`,
    `SCORING_API_URL=${scoringApiUrl || ''}`,
    `SCORING_CLIENT_PRIVATE_JWK=${scoringClientJwk || ''}`,
    `SCORING_WEBHOOK_PUBLIC_JWK=${scoringWebhookPublicJwk || ''}`,
    `SCORING_WEBHOOK_URL=${scoringApiUrl ? `http://${backendInternalHost}:8000/api/v2/webhooks/scoring` : ''}`,
    `SCORING_LLM_PROVIDER=${scoringLlmProvider || ''}`,
    `LLM_PROVIDER=${llmProvider}`,
    `MISTRAL_API_KEY=${envVars['MISTRAL_API_KEY'] || ''}`,
    `MISTRAL_MODEL=${envVars['MISTRAL_MODEL'] || 'mistral-small-latest'}`,
    `GEMINI_API_KEY=${envVars['GEMINI_API_KEY'] || ''}`,
    `GEMINI_MODEL=${envVars['GEMINI_MODEL'] || 'gemini-2.5-flash'}`,
    `MERCURE_URL=http://${mercureInternalHost}/.well-known/mercure`,
    `MERCURE_PUBLIC_URL=${fullDomain}/.well-known/mercure`,
    `MERCURE_JWT_SECRET=${mercureJwtSecret}`,
    `MERCURE_JWT_ISSUER=linkedin-parser`,
    `GOOGLE_CLIENT_ID=${envVars['GOOGLE_CLIENT_ID'] || ''}`,
    `GOOGLE_CLIENT_SECRET=${envVars['GOOGLE_CLIENT_SECRET'] || ''}`,
    `GOOGLE_REDIRECT_URI=${envVars['GOOGLE_REDIRECT_URI'] || ''}`,
    `JWT_SECRET=${jwtSecret}`,
    `DEV_AUTH=true`,
    `CREATE_MOCK_DATA=${createMockData}`,
    `EXTENSION_ID=${envVars['EXTENSION_ID'] || ''}`,
    `ADMIN_EMAILS=${adminEmails || ''}`,
    `ADMIN_EMAIL=${envVars['ADMIN_EMAIL'] || adminEmails || 'dkoldyaev@gmail.com'}`,
    `ADMIN_PASSWORD=${envVars['ADMIN_PASSWORD'] || 'AdminSecure2026!'}`,
    `PORT=8000`,
    // Billing: quotas, plans and the payment adapter (backend-symfony/.env "billing" block documents each)
    `BILLING_ENABLED=${envValue('BILLING_ENABLED', 'true')}`,
    `BILLING_FREE_SCORINGS_PER_DAY=${envValue('BILLING_FREE_SCORINGS_PER_DAY', '10')}`,
    `BILLING_DAY_TIMEZONE=${envValue('BILLING_DAY_TIMEZONE', 'UTC')}`,
    `BILLING_ADMINS_UNLIMITED=${envValue('BILLING_ADMINS_UNLIMITED', 'true')}`,
    `BILLING_CURRENCY=${envValue('BILLING_CURRENCY', 'USD')}`,
    `BILLING_PLANS=${envValue('BILLING_PLANS', DEFAULT_BILLING_PLANS)}`,
    `PAYMENT_GATEWAY=${envValue('PAYMENT_GATEWAY', 'mock')}`,
    `PAYMENT_MOCK_SECRET=${paymentMockSecret}`,
    `STRIPE_SECRET_KEY=${envValue('STRIPE_SECRET_KEY')}`,
    `STRIPE_WEBHOOK_SECRET=${envValue('STRIPE_WEBHOOK_SECRET')}`,
  ].join('\n');
}

async function runSymfonyCliCommandsViaSchedule(composeId, composeAppName, adminEmails, shouldCreateMocks) {
  const cliParts = [];
  if (adminEmails) {
    for (const email of adminEmails.split(',').map((e) => e.trim()).filter(Boolean)) {
      cliParts.push(`php bin/console user:create ${email} --admin --no-interaction`);
      cliParts.push(`php bin/console user:make_admin ${email} --no-interaction`);
    }
  }
  if (shouldCreateMocks) {
    cliParts.push('php bin/console mock:create --force --no-interaction');
  }

  if (cliParts.length === 0) return;

  const fullCommand = cliParts.join(' && ');
  console.log(`\n⚙️  Running Symfony CLI commands inside container (${fullCommand})...`);

  try {
    const existingSchedules = (await dokployRequest(`/schedule.list?id=${composeId}&scheduleType=compose`)) || [];
    let cliSchedule = Array.isArray(existingSchedules)
      ? existingSchedules.find((s) => s.name === 'symfony-cli-init')
      : null;

    if (!cliSchedule) {
      cliSchedule = await dokployRequest('/schedule.create', 'POST', {
        name: 'symfony-cli-init',
        cronExpression: '0 0 31 2 *',
        appName: composeAppName,
        serviceName: 'app',
        shellType: 'sh',
        scheduleType: 'compose',
        command: fullCommand,
        composeId: composeId,
        enabled: false,
      });
    } else {
      await dokployRequest('/schedule.update', 'POST', {
        scheduleId: cliSchedule.scheduleId,
        name: 'symfony-cli-init',
        cronExpression: '0 0 31 2 *',
        appName: composeAppName,
        serviceName: 'app',
        shellType: 'sh',
        scheduleType: 'compose',
        command: fullCommand,
        composeId: composeId,
        enabled: false,
      });
    }

    const scheduleId = cliSchedule?.scheduleId || (
      ((await dokployRequest(`/schedule.list?id=${composeId}&scheduleType=compose`)) || []).find((s) => s.name === 'symfony-cli-init')?.scheduleId
    );

    if (scheduleId) {
      await dokployRequest('/schedule.runManually', 'POST', { scheduleId });
      console.log('  ✅ Symfony CLI commands (user:create, user:make_admin, mock:create) executed!');
    }
  } catch (err) {
    console.log(`  ℹ️  Note: Symfony CLI commands are also executed automatically by docker-entrypoint.sh on startup (${err.message}).`);
  }
}

async function ensureCompose(environmentId, existingComposes, name, matchLegacy) {
  let compose = existingComposes.find((c) => c.name === name) || (matchLegacy ? existingComposes.find(matchLegacy) : null);
  if (!compose) {
    console.log(`🚀 Creating compose application "${name}"...`);
    compose = await dokployRequest('/compose.create', 'POST', {
      name,
      environmentId,
      sourceType: 'github',
      composeType: 'docker-compose',
    });
    console.log(`✅ Compose "${name}" created (ID: ${compose.composeId})`);
  } else {
    console.log(`ℹ️  Compose "${compose.name}" already exists (ID: ${compose.composeId})`);
  }
  return dokployRequest(`/compose.one?composeId=${compose.composeId}`);
}

async function configureCompose({ compose, name, repository, branch, githubId, env, serviceNames, networkId, enableSubmodules }) {
  await dokployRequest('/compose.update', 'POST', {
    composeId: compose.composeId,
    name,
    sourceType: 'github',
    repository,
    owner: 'dkoldyaev',
    branch,
    githubId,
    composePath: './docker-compose.yml',
    composeType: 'docker-compose',
    enableSubmodules,
    isolatedDeployment: false,
    autoDeploy: true,
    triggerType: 'push',
    command: '',
    env,
    serviceNetworks: serviceNames.map((serviceName) => ({ serviceName, networkIds: [networkId], detachDokployNetwork: false })),
  });
  await dokployRequest('/compose.saveEnvironment', 'POST', {
    composeId: compose.composeId,
    env,
    createEnvFile: true,
  });
  console.log(`✅ ${name}: dkoldyaev/${repository} (${branch}), services [${serviceNames.join(', ')}] on the environment network`);
}

async function triggerComposeDeploy(compose, label) {
  const triggeredAt = Date.now() - 2000;
  await dokployRequest('/compose.deploy', 'POST', {
    composeId: compose.composeId,
    title: `Deploy ${label} (${envName})`,
    description: `Deploy ${label} for environment ${envName}`,
    freshVolumes: resetDb,
  });
  console.log(`✅ Deployment of ${label} triggered`);
  return triggeredAt;
}

async function waitForDeployment(compose, label, triggeredAt, dashboardUrl) {
  const deployTimeoutMs = 20 * 60 * 1000;
  const deployStart = Date.now();
  console.log(`\n⏳ Waiting for ${label} build and deployment...`);
  while (Date.now() - deployStart < deployTimeoutMs) {
    let deployments = null;
    try {
      deployments = await dokployRequest(`/deployment.allByCompose?composeId=${compose.composeId}`);
    } catch (pollErr) {
      process.stdout.write(`  ... waiting for Dokploy API during heavy build (${Math.round((Date.now() - deployStart) / 1000)}s): ${pollErr.message.slice(0, 60)}\r`);
      await new Promise((r) => setTimeout(r, 5000));
      continue;
    }
    const latest = deployments?.[0];
    if (latest && new Date(latest.createdAt).getTime() >= triggeredAt) {
      if (latest.status === 'done') {
        console.log(`\n\x1b[32m✅ ${label} deployed (${Math.round((Date.now() - deployStart) / 1000)}s)\x1b[0m`);
        return;
      }
      if (latest.status === 'error') {
        let errorLog = '';
        try {
          errorLog = await dokployRequest(`/deployment.readLogs?deploymentId=${latest.deploymentId}&tail=50`);
        } catch {
          // ignore
        }
        console.error(`\n\x1b[31m❌ ${label} deployment failed: ${latest.errorMessage || 'Docker command failed'}\x1b[0m`);
        if (errorLog) console.error('\nBuild logs:\n', errorLog);
        console.error(`\n🌐 Build logs in Dokploy dashboard:\n  ${dashboardUrl}/compose/${compose.composeId}\n`);
        throw new Error(`${label} deployment failed`);
      }
      process.stdout.write(`  ... ${label}: \x1b[33m${latest.status}\x1b[0m (${Math.round((Date.now() - deployStart) / 1000)}s)\r`);
    }
    await new Promise((r) => setTimeout(r, 4000));
  }
  throw new Error(`${label}: deployment timeout reached (20 minutes). Please check Dokploy dashboard.`);
}

async function main() {
  console.log(`\n\x1b[36m=== Dokploy Deployment: "${envName}" ===\x1b[0m\n`);
  console.log(`📌 Git branch: \x1b[32m${gitBranch}\x1b[0m`);
  console.log(`📌 Environment name: \x1b[32m${envName}\x1b[0m`);
  if (enableMockData) {
    console.log(`📌 Mock data generation: \x1b[33mENABLED (CREATE_MOCK_DATA=true + php bin/console mock:create)\x1b[0m`);
  }
  if (enableMockLlm) {
    console.log(`📌 Mock LLM service: \x1b[33mENABLED (LLM_PROVIDER=mock)\x1b[0m`);
  }
  console.log(`📌 Companion stacks: \x1b[32m${selectedSatellites.join(', ') || 'none'}\x1b[0m`);

  // 1. Fetch Project and GitHub provider
  console.log(`🔍 Connecting to Dokploy and searching for project "${projectName}"...`);
  const projects = await dokployRequest('/project.all');
  const project = (projects || []).find((p) => p.name?.toLowerCase() === projectName.toLowerCase());
  if (!project) {
    throw new Error(`Project "${projectName}" not found in Dokploy!`);
  }
  const projectId = project.projectId;

  const githubProviders = await dokployRequest('/github.githubProviders');
  const githubProvider = (githubProviders || []).find(
    (g) =>
      g.gitProvider?.name?.includes('Dokploy-dkoldyaev') ||
      g.githubAppName?.includes('dokploy-dkoldyaev')
  ) || (githubProviders || [])[0];

  if (!githubProvider) {
    throw new Error('GitHub provider not found in Dokploy!');
  }
  const githubId = githubProvider.githubId;

  console.log(`✅ Project: ${project.name} (${projectId})`);
  console.log(`✅ GitHub Provider: ${githubProvider.githubAppName || githubProvider.gitProvider?.name} (${githubId})`);

  // 2. Find or Create Environment
  let projectDetails = await dokployRequest(`/project.one?projectId=${projectId}`);
  let env = (projectDetails.environments || []).find((e) => e.name === envName);

  if (!env) {
    console.log(`\n🚀 Creating new environment "${envName}"...`);
    env = await dokployRequest('/environment.create', 'POST', {
      name: envName,
      projectId: projectId,
      description: `Automatically created for branch ${gitBranch}`,
    });
    console.log(`✅ Environment created (ID: ${env.environmentId})`);
  } else {
    console.log(`\nℹ️  Environment already exists (ID: ${env.environmentId})`);
  }

  const environmentId = env.environmentId;
  const envDetails = await dokployRequest(`/environment.one?environmentId=${environmentId}`);

  // 3. Setup Isolated Environment Overlay Network
  console.log(`\n🌐 Checking isolated network for environment "${envName}"...`);
  // Project slug in the name keeps environments of different Dokploy projects (both "dev") apart
  const envNetName = `${envName}-${projectName.replace(/[^a-zA-Z0-9]/g, '').toLowerCase()}-net`;
  const allNetworks = (await dokployRequest('/network.all')) || [];
  let envNet = allNetworks.find((n) => n.name === envNetName);

  if (!envNet) {
    console.log(`🚀 Creating isolated overlay network "${envNetName}"...`);
    envNet = await dokployRequest('/network.create', 'POST', {
      name: envNetName,
      driver: 'overlay',
      attachable: true,
    });
    console.log(`✅ Network created (ID: ${envNet.networkId})`);
  } else {
    console.log(`ℹ️  Network "${envNetName}" already exists (ID: ${envNet.networkId})`);
  }

  // 4. Find or Create PostgreSQL Database
  console.log('\n🐘 Checking PostgreSQL database service...');
  const existingPgList = envDetails.postgres || [];
  let pgService = existingPgList.find((p) => p.name === 'db') || existingPgList[0];

  if (!pgService) {
    console.log('🚀 Creating PostgreSQL service "db"...');
    const pgPassword = crypto.randomBytes(12).toString('hex');
    const createdPg = await dokployRequest('/postgres.create', 'POST', {
      name: 'db',
      databaseName: 'postgres',
      databaseUser: 'postgres',
      databasePassword: pgPassword,
      dockerImage: 'postgres:16-alpine',
      environmentId: environmentId,
    });
    console.log(`✅ PostgreSQL created (ID: ${createdPg.postgresId}). Attaching to ${envNetName}...`);
    await dokployRequest('/postgres.update', 'POST', {
      postgresId: createdPg.postgresId,
      networkIds: [envNet.networkId],
      detachDokployNetwork: true,
    });
    await dokployRequest('/postgres.deploy', 'POST', {
      postgresId: createdPg.postgresId,
    });
    pgService = await dokployRequest(`/postgres.one?postgresId=${createdPg.postgresId}`);
    console.log(`✅ PostgreSQL deployed: ${pgService.appName}`);
  } else {
    pgService = await dokployRequest(`/postgres.one?postgresId=${pgService.postgresId}`);
    if (!pgService.networkIds?.includes(envNet.networkId) || !pgService.detachDokployNetwork) {
      console.log(`🔄 Updating PostgreSQL to attach to ${envNetName} and detach from dokploy-network...`);
      await dokployRequest('/postgres.update', 'POST', {
        postgresId: pgService.postgresId,
        networkIds: [envNet.networkId],
        detachDokployNetwork: true,
      });
      await dokployRequest('/postgres.deploy', 'POST', {
        postgresId: pgService.postgresId,
      });
      pgService = await dokployRequest(`/postgres.one?postgresId=${pgService.postgresId}`);
    }
    console.log(`ℹ️  PostgreSQL ready: ${pgService.appName}`);
  }

  // 5. Find or Create Redis Service
  console.log('\n🔴 Checking Redis service...');
  const existingRedisList = envDetails.redis || [];
  let redisService = existingRedisList.find((r) => r.name === 'redis') || existingRedisList[0];

  if (!redisService) {
    console.log('🚀 Creating Redis service "redis"...');
    const redisPassword = crypto.randomBytes(12).toString('hex');
    const createdRedis = await dokployRequest('/redis.create', 'POST', {
      name: 'redis',
      databasePassword: redisPassword,
      dockerImage: 'redis:7',
      environmentId: environmentId,
    });
    console.log(`✅ Redis created (ID: ${createdRedis.redisId}). Attaching to ${envNetName}...`);
    await dokployRequest('/redis.update', 'POST', {
      redisId: createdRedis.redisId,
      networkIds: [envNet.networkId],
      detachDokployNetwork: true,
    });
    await dokployRequest('/redis.deploy', 'POST', {
      redisId: createdRedis.redisId,
    });
    redisService = await dokployRequest(`/redis.one?redisId=${createdRedis.redisId}`);
    console.log(`✅ Redis deployed: ${redisService.appName}`);
  } else {
    redisService = await dokployRequest(`/redis.one?redisId=${redisService.redisId}`);
    if (!redisService.networkIds?.includes(envNet.networkId) || !redisService.detachDokployNetwork) {
      console.log(`🔄 Updating Redis to attach to ${envNetName} and detach from dokploy-network...`);
      await dokployRequest('/redis.update', 'POST', {
        redisId: redisService.redisId,
        networkIds: [envNet.networkId],
        detachDokployNetwork: true,
      });
      await dokployRequest('/redis.deploy', 'POST', {
        redisId: redisService.redisId,
      });
      redisService = await dokployRequest(`/redis.one?redisId=${redisService.redisId}`);
    }
    console.log(`ℹ️  Redis ready: ${redisService.appName}`);
  }

  // 6. Find or Create Compose Applications (app + companion stacks)
  console.log('\n📦 Checking Compose applications...');
  const existingComposes = envDetails.compose || [];
  let composeApp = await ensureCompose(
    environmentId,
    existingComposes,
    customAppName,
    (c) => !SATELLITES.some((sat) => sat.name === c.name),
  );
  const composeId = composeApp.composeId;

  const telegramToken = envValue('TELEGRAM_BOT_TOKEN');
  const satellites = {};
  for (const sat of SATELLITES) {
    const existing = existingComposes.find((c) => c.name === sat.name);
    let selected = selectedSatellites.includes(sat.name);
    if (selected && sat.name === 'telegram-bot' && !telegramToken) {
      const existingToken = existing
        ? parseEnvString((await dokployRequest(`/compose.one?composeId=${existing.composeId}`)).env).TELEGRAM_BOT_TOKEN
        : '';
      if (!existingToken) {
        console.log('\x1b[33m⚠️  TELEGRAM_BOT_TOKEN is not set (.env or process env): telegram-bot is skipped.\x1b[0m');
        selected = false;
      }
    }
    if (!selected && !existing) continue;
    const compose = selected
      ? await ensureCompose(environmentId, existingComposes, sat.name)
      : await dokployRequest(`/compose.one?composeId=${existing.composeId}`);
    satellites[sat.name] = {
      ...sat,
      compose,
      selected,
      currentEnv: parseEnvString(compose.env),
      // Compose service name = DNS alias on the isolated environment network. Container names
      // (`${appName}-linkedin-parser-…`) exceed the 63-char DNS label limit and do not resolve.
      url: `http://${sat.service}:${sat.port}`,
    };
  }

  // 7. Inter-service RS256 keys: generated once, kept in the environment env (DEPLOY_JWK_*)
  const envStore = parseEnvString(envDetails.env);
  const keyStore = {};
  for (const [key, kid] of [
    ['DEPLOY_JWK_APP_PARSER', `app-parser-${envName}`],
    ['DEPLOY_JWK_BOT_PARSER', `bot-parser-${envName}`],
    ['DEPLOY_JWK_BOT_SCORING', `bot-scoring-${envName}`],
    ['DEPLOY_JWK_APP_SCORING', `app-scoring-${envName}`],
    ['DEPLOY_JWK_PARSER_WEBHOOK', `parser-webhook-${envName}`],
    ['DEPLOY_JWK_SCORING_WEBHOOK', `scoring-webhook-${envName}`],
  ]) {
    keyStore[key] = envStore[key] || generatePrivateJwk(kid);
  }
  // Shared secret between the app and its payment-mock container (API token + webhook HMAC)
  keyStore.DEPLOY_PAYMENT_MOCK_SECRET = envStore.DEPLOY_PAYMENT_MOCK_SECRET || crypto.randomBytes(24).toString('hex');

  // 8. Generate and save environment variables
  const DOKPLOY_BASE_DOMAIN = envVars['DOKPLOY_BASE_DOMAIN'] || process.env.DOKPLOY_BASE_DOMAIN || '.linkedinparser.build.dkoldyaev.com';
  const normalizedBase = DOKPLOY_BASE_DOMAIN.startsWith('.') ? DOKPLOY_BASE_DOMAIN : `.${DOKPLOY_BASE_DOMAIN}`;
  const projectSlug = projectName.replace(/[^a-zA-Z0-9]/g, '');
  const domainHost = normalizedBase.includes(projectSlug)
    ? `${envName}${normalizedBase}`
    : `${envName}.${projectSlug}${normalizedBase}`;
  const adminEmails = customAdminArg || envVars['ADMIN_EMAILS'] || 'dkoldyaev@gmail.com';
  const llmProvider = (enableMockLlm || enableMockData) ? 'mock' : envValue('LLM_PROVIDER', 'mistral');
  for (const name of ['SCORING_MISTRAL_MODEL', 'SCORING_GEMINI_MODEL']) {
    if (/(^|-)latest$/i.test(envValue(name))) {
      throw new Error(`${name}="${envValue(name)}" is a floating alias: scoring-api needs an exact model version.`);
    }
  }
  const parserSat = satellites['parser-api'];
  const scoringSat = satellites['scoring-api'];
  const botSat = satellites['telegram-bot'];

  const composeEnv = generateComposeEnv({
    domainHost,
    composeAppName: composeApp.appName,
    pgAppName: pgService.appName,
    pgUser: pgService.databaseUser,
    pgPassword: pgService.databasePassword,
    pgDbName: pgService.databaseName,
    redisAppName: redisService.appName,
    redisPassword: redisService.databasePassword,
    adminEmails,
    parserApiUrl: parserSat?.url,
    parserClientJwk: parserSat ? keyStore.DEPLOY_JWK_APP_PARSER : '',
    scoringApiUrl: scoringSat?.url,
    scoringClientJwk: scoringSat ? keyStore.DEPLOY_JWK_APP_SCORING : '',
    scoringWebhookPublicJwk: scoringSat ? encodeJwk(publicJwkOf(keyStore.DEPLOY_JWK_SCORING_WEBHOOK)) : '',
    scoringLlmProvider: enableMockLlm || enableMockData ? 'mock' : '',
    paymentMockSecret: keyStore.DEPLOY_PAYMENT_MOCK_SECRET,
  });

  const satelliteEnvs = {
    'parser-api': () => [
      `APP_NAME_PREFIX=${parserSat.compose.appName}`,
      `LOG_LEVEL=info`,
      `PARSER_CLIENT_PUBLIC_JWK=${encodeJwk({
        keys: [publicJwkOf(keyStore.DEPLOY_JWK_APP_PARSER), publicJwkOf(keyStore.DEPLOY_JWK_BOT_PARSER)],
      })}`,
      `PARSER_WEBHOOK_PRIVATE_JWK=${keyStore.DEPLOY_JWK_PARSER_WEBHOOK}`,
      `PARSER_JWT_AUDIENCE=parser-api`,
    ],
    'scoring-api': () => {
      const scoringUrl = scoringSat.url;
      return [
        `APP_NAME_PREFIX=${scoringSat.compose.appName}`,
        `APP_SECRET=${scoringSat.currentEnv.APP_SECRET || crypto.randomBytes(24).toString('hex')}`,
        `APP_URL=${scoringUrl}`,
        `DEFAULT_URI=${scoringUrl}`,
        `DATABASE_URL=postgresql://${pgService.databaseUser}:${pgService.databasePassword}@${pgService.appName}:5432/scoring_api?serverVersion=16&charset=utf8`,
        `MESSENGER_TRANSPORT_DSN=doctrine://default`,
        `LLM_PROVIDER=${llmProvider}`,
        `MISTRAL_API_KEY=${envValue('MISTRAL_API_KEY')}`,
        // scoring-api caches results per model, so it needs exact versions (no "-latest" aliases)
        `MISTRAL_MODEL=${envValue('SCORING_MISTRAL_MODEL', 'mistral-small-2603')}`,
        `GEMINI_API_KEY=${envValue('GEMINI_API_KEY')}`,
        `GEMINI_MODEL=${envValue('SCORING_GEMINI_MODEL', 'gemini-2.5-flash')}`,
        `MOCK_MODEL=`,
        `SCORING_WEBHOOK_PRIVATE_JWK=${keyStore.DEPLOY_JWK_SCORING_WEBHOOK}`,
        `SCORING_CLIENT_PUBLIC_JWK=${encodeJwk({
          keys: [publicJwkOf(keyStore.DEPLOY_JWK_APP_SCORING), publicJwkOf(keyStore.DEPLOY_JWK_BOT_SCORING)],
        })}`,
      ];
    },
    'telegram-bot': () => [
      `APP_NAME_PREFIX=${botSat.compose.appName}`,
      `LOG_LEVEL=info`,
      `TELEGRAM_BOT_TOKEN=${telegramToken || botSat.currentEnv.TELEGRAM_BOT_TOKEN}`,
      `BOT_ALLOWED_USER_IDS=${envValue('BOT_ALLOWED_USER_IDS', botSat.currentEnv.BOT_ALLOWED_USER_IDS || '')}`,
      `BOT_LANGUAGE=${envValue('BOT_LANGUAGE', 'ru')}`,
      `BOT_PUBLIC_URL=${botSat.url}`,
      `PARSER_API_URL=${parserSat?.url || ''}`,
      `PARSER_CLIENT_PRIVATE_JWK=${keyStore.DEPLOY_JWK_BOT_PARSER}`,
      `PARSER_JWT_AUDIENCE=parser-api`,
      `SCORING_API_URL=${scoringSat?.url || ''}`,
      `SCORING_CLIENT_PRIVATE_JWK=${keyStore.DEPLOY_JWK_BOT_SCORING}`,
      `SCORING_WEBHOOK_PUBLIC_JWK=${encodeJwk(publicJwkOf(keyStore.DEPLOY_JWK_SCORING_WEBHOOK))}`,
      `SCORING_LLM_PROVIDER=${enableMockLlm || enableMockData ? 'mock' : ''}`,
    ],
  };
  if (botSat?.selected && (!parserSat || !scoringSat)) {
    throw new Error('telegram-bot needs parser-api and scoring-api in the same environment (add them to --services).');
  }
  if (botSat?.selected && !envValue('BOT_ALLOWED_USER_IDS', botSat.currentEnv.BOT_ALLOWED_USER_IDS || '')) {
    console.log('\x1b[33m⚠️  BOT_ALLOWED_USER_IDS is empty: any Telegram user can run scorings with this bot.\x1b[0m');
  }

  console.log('\n⚙️  Configuring Compose applications...');
  await configureCompose({
    compose: composeApp,
    name: customAppName,
    repository: projectName,
    branch: gitBranch,
    githubId,
    env: composeEnv,
    serviceNames: ['frontend', 'app', 'mercure', 'payment-mock'],
    networkId: envNet.networkId,
    enableSubmodules: true,
  });

  for (const sat of Object.values(satellites).filter((s) => s.selected)) {
    await configureCompose({
      compose: sat.compose,
      name: sat.name,
      repository: sat.repo,
      branch: envValue(sat.branchVar, 'main'),
      githubId,
      env: satelliteEnvs[sat.name]().join('\n'),
      serviceNames: [sat.service],
      networkId: envNet.networkId,
      enableSubmodules: false,
    });
  }

  // The environment env mirrors the app env and stores the inter-service keys for the next run
  const keyLines = Object.entries(keyStore).map(([k, v]) => `${k}=${v}`).join('\n');
  await dokployRequest('/environment.update', 'POST', {
    environmentId: environmentId,
    env: `${composeEnv}\n${keyLines}`,
  });
  console.log('✅ Environment variables saved (compose + environment level)');

  // 9. Setup Traefik Domains
  console.log('\n🌐 Configuring Traefik domain routes...');
  const existingDomains = (await dokployRequest(`/domain.byComposeId?composeId=${composeId}`)) || [];

  const requiredDomains = [
    { host: domainHost, path: '/', port: 3000, serviceName: 'frontend', label: 'Next.js Frontend' },
    { host: domainHost, path: '/api', port: 8000, serviceName: 'app', label: 'Symfony Backend API' },
    { host: domainHost, path: '/admin', port: 8000, serviceName: 'app', label: 'Symfony EasyAdmin' },
    { host: domainHost, path: '/bundles', port: 8000, serviceName: 'app', label: 'Symfony Bundle Assets' },
    { host: domainHost, path: '/admin-assets', port: 8000, serviceName: 'app', label: 'Symfony Admin Assets' },
    { host: domainHost, path: '/extension.zip', port: 8000, serviceName: 'app', label: 'Browser Extension Zip' },
    { host: domainHost, path: '/.well-known/mercure', port: 80, serviceName: 'mercure', label: 'Mercure SSE' },
    { host: domainHost, path: '/mock-pay', port: 4010, serviceName: 'payment-mock', label: 'Mock payment gateway' },
  ];

  for (const dom of requiredDomains) {
    const existing = existingDomains.find(
      (d) => d.host === dom.host && (d.path === dom.path || (!d.path && dom.path === '/')) && d.serviceName === dom.serviceName
    );

    if (existing) {
      console.log(`  🔄 Updating existing domain for ${dom.label} (${dom.path} -> ${dom.serviceName}:${dom.port})...`);
      await dokployRequest('/domain.update', 'POST', {
        domainId: existing.domainId,
        host: dom.host,
        path: dom.path,
        port: dom.port,
        serviceName: dom.serviceName,
        https: true,
        certificateType: 'letsencrypt',
        domainType: 'compose',
        enabled: true,
        stripPath: false,
      });
      console.log('  ✅ Domain updated');
    } else {
      console.log(`  ➕ Creating domain https://${dom.host}${dom.path} -> ${dom.serviceName}:${dom.port} (${dom.label})...`);
      await dokployRequest('/domain.create', 'POST', {
        composeId: composeId,
        host: dom.host,
        path: dom.path,
        port: dom.port,
        serviceName: dom.serviceName,
        domainType: 'compose',
        https: true,
        certificateType: 'letsencrypt',
        stripPath: false,
      });
      console.log('  ✅ Domain created');
    }
  }

  for (const existing of existingDomains) {
    const isRequired = requiredDomains.some(
      (dom) => dom.host === existing.host && (dom.path === existing.path || (!existing.path && dom.path === '/')) && dom.serviceName === existing.serviceName
    );
    if (!isRequired) {
      console.log(`  🗑️  Deleting obsolete domain https://${existing.host}${existing.path || ''} -> ${existing.serviceName}:${existing.port}...`);
      await dokployRequest('/domain.delete', 'POST', { domainId: existing.domainId });
    }
  }

  // 10. Trigger Deploy: companion stacks first, then the app, the bot last
  const dashboardUrl = `${DOKPLOY_URL_RAW}/dashboard/project/${projectId}/environment/${environmentId}`;
  if (skipDeploy) {
    console.log('\n⏩ Flag --skip-deploy: deployment skipped.');
  } else {
    console.log('\n🚀 Triggering deployments...');
    const order = [parserSat, scoringSat, { name: customAppName, compose: composeApp, selected: true }, botSat]
      .filter((x) => x?.selected);
    const triggered = [];
    for (const item of order) {
      triggered.push({ ...item, triggeredAt: await triggerComposeDeploy(item.compose, item.name) });
    }
    const failures = [];
    for (const item of triggered) {
      try {
        await waitForDeployment(item.compose, item.name, item.triggeredAt, dashboardUrl);
      } catch (err) {
        failures.push(err.message);
      }
    }
    if (failures.length) {
      throw new Error(failures.join('; '));
    }
  }

  // 11. Wait for app and frontend containers to start and become ready
  if (!skipDeploy) {
    console.log('\n\x1b[34m🔍 Waiting for app and frontend containers to start up...\x1b[0m');
    const containerWaitStart = Date.now();
    let appContainerId = null;

    while (Date.now() - containerWaitStart < 120000) {
      const containers = (await dokployRequest('/docker.getContainers')) || [];
      const running = containers.find(
        (c) => c.name && c.name.includes(composeApp.appName) && c.name.includes('-app') && c.state === 'running'
      );
      if (running) {
        appContainerId = running.containerId;
        console.log(`  ✅ Found running Symfony app container: ${running.name}`);
        break;
      }
      await new Promise((r) => setTimeout(r, 3000));
    }

    if (appContainerId) {
      console.log('  ⏳ Waiting for Symfony FrankenPHP startup log...');
      const startupWaitStart = Date.now();
      while (Date.now() - startupWaitStart < 120000) {
        try {
          const logs = await dokployRequest(`/compose.readLogs?composeId=${composeId}&containerId=${appContainerId}&tail=100`);
          if (logs && (logs.includes('Starting FrankenPHP') || logs.includes('Caddy') || logs.includes('Database initialized successfully'))) {
            console.log('\n\x1b[32m✅ Symfony Backend container started and initialized!\x1b[0m');
            break;
          }
        } catch {
          // ignore
        }
        await new Promise((r) => setTimeout(r, 4000));
      }
    }

    // 12. Execute Symfony CLI commands (user:create, user:make_admin, mock:create)
    await runSymfonyCliCommandsViaSchedule(
      composeId,
      composeApp.appName,
      adminEmails,
      enableMockData || envVars['CREATE_MOCK_DATA'] === 'true'
    );
  }

  // 13. Optional Health Check
  if (runCheck) {
    console.log('\n--- VERIFYING DEPLOYED ENVIRONMENT ---');
    try {
      const feRes = await fetch(`https://${domainHost}/`);
      console.log(`Frontend SPA (https://${domainHost}/): ${feRes.status} ${feRes.statusText}`);
    } catch (err) {
      console.error(`❌ Frontend check failed: ${err.message}`);
    }

    try {
      const apiRes = await fetch(`https://${domainHost}/api/health`);
      const apiBody = await apiRes.text();
      console.log(`Symfony API Health (https://${domainHost}/api/health): ${apiRes.status} ${apiRes.statusText} -> ${apiBody}`);
    } catch (err) {
      console.error(`❌ API Health check failed: ${err.message}`);
    }

    try {
      const corsRes = await fetch(`https://${domainHost}/.well-known/mercure`, {
        method: 'OPTIONS',
        headers: {
          Origin: `https://${domainHost}`,
          'Access-Control-Request-Method': 'GET',
          'Access-Control-Request-Headers': 'authorization',
        },
      });
      console.log(`Mercure OPTIONS preflight: ${corsRes.status}`);
    } catch (err) {
      console.error(`❌ Mercure check failed: ${err.message}`);
    }
  }

  // Summary
  console.log('\n\x1b[32m🎉 Environment successfully configured!\x1b[0m\n');
  console.log(`🌐 Dokploy Dashboard: ${DOKPLOY_URL_RAW}/dashboard/project/${projectId}/environment/${environmentId}/compose/${composeId}`);
  console.log(`💻 Frontend (SPA):     https://${domainHost}`);
  console.log(`🔗 Backend API:        https://${domainHost}/api/health`);
  console.log(`🛡️  Admin Panel:        https://${domainHost}/admin`);
  console.log(`📡 Mercure SSE:        https://${domainHost}/.well-known/mercure`);
  console.log(`🐘 Postgres AppName:   ${pgService.appName}`);
  console.log(`🔴 Redis AppName:      ${redisService.appName}`);
  for (const sat of Object.values(satellites)) {
    console.log(`🧩 ${sat.name.padEnd(18)}${sat.url}${sat.selected ? '' : ' (not reconfigured)'}`);
  }
  console.log(`🌿 Git Branch:         ${gitBranch}\n`);
}

main().catch((err) => {
  console.error('\n\x1b[31m❌ Script execution error:\x1b[0m', err.message);
  process.exit(1);
});
