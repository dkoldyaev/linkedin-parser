import fs from 'node:fs';
import path from 'node:path';
import https from 'node:https';

const envPath = path.resolve(process.cwd(), '.env');
const envVars = {};
for (const candidate of ['/home/developer/.config/secrets/credentials.env', envPath]) {
  if (!fs.existsSync(candidate)) continue;
  const envContent = fs.readFileSync(candidate, 'utf-8');
  for (const line of envContent.split('\n')) {
    const trimmed = line.trim();
    if (!trimmed || trimmed.startsWith('#')) continue;
    const clean = trimmed.startsWith('export ') ? trimmed.slice(7).trim() : trimmed;
    const eq = clean.indexOf('=');
    if (eq !== -1) {
      let val = clean.substring(eq + 1).trim();
      if ((val.startsWith('"') && val.endsWith('"')) || (val.startsWith("'") && val.endsWith("'"))) {
        val = val.slice(1, -1);
      }
      envVars[clean.substring(0, eq).trim()] = val;
    }
  }
}

const API_KEY = envVars.DOKPLOY_API_KEY || process.env.DOKPLOY_API_KEY;
const BASE_URL = (envVars.DOKPLOY_URL || process.env.DOKPLOY_URL || 'https://dokploy.build.dkoldyaev.com').replace(/\/+$/, '');

function dokployRequest(endpoint, method = 'GET', body = null) {
  return new Promise((resolve, reject) => {
    const url = new URL(`${BASE_URL}/api${endpoint}`);
    const options = {
      method,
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

async function main() {
  const envName = process.argv[2];
  if (!envName) {
    console.error('Usage: node scripts/read-dokploy-logs.mjs <environment-name>');
    process.exit(1);
  }

  const projectName = envVars.PROJECT_NAME || 'linkedin-parser';
  console.log(`🔍 Fetching project ${projectName}...`);
  const projects = await dokployRequest('/project.all');
  const project = (projects || []).find((p) => p.name?.toLowerCase() === projectName.toLowerCase());
  if (!project) throw new Error(`Project ${projectName} not found`);

  const devEnv = project.environments?.find((e) => e.name === envName);
  if (!devEnv) throw new Error(`Environment ${envName} not found`);

  const composes = devEnv.compose || [];
  if (composes.length === 0) throw new Error(`No compose application found in environment ${envName}`);

  const allContainers = (await dokployRequest('/docker.getContainers')) || [];

  // One section per container of every compose stack (app, parser-api, scoring-api, telegram-bot)
  for (const listed of composes) {
    const compose = await dokployRequest(`/compose.one?composeId=${listed.composeId}`);
    const prefix = `${compose.appName}-`; // Dokploy appName prefixes every container of the stack
    const containers = allContainers.filter((c) => c.name?.startsWith(prefix));
    console.log(`\n📦 Compose "${compose.name}" (${compose.composeId}): ${containers.map((c) => c.name).join(', ') || 'no containers'}`);
    for (const c of containers) {
      try {
        const logs = await dokployRequest(`/compose.readLogs?composeId=${compose.composeId}&containerId=${c.containerId}&tail=50`);
        console.log(`--- ${c.name} (${c.state}) ---\n`, logs);
      } catch (err) {
        console.log(`--- ${c.name} (${c.state}) --- logs unavailable: ${err.message}`);
      }
    }
  }
}

main().catch(console.error);
