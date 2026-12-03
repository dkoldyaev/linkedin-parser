"""RS256 JWT for calls to the standalone parser-api (github.com/dkoldyaev/parser-api).

The private RSA JWK is configured in PARSER_CLIENT_PRIVATE_JWK (raw JSON or base64 JSON, single JWK or JWKS);
its public part must be listed in parser-api's PARSER_CLIENT_PUBLIC_JWK.
"""
import base64
import json
import os
import time
from functools import lru_cache
from typing import Any, Dict, Optional

import jwt
from jwt.algorithms import RSAAlgorithm

TOKEN_TTL_SECONDS = 300


def parse_jwk(raw: str) -> Dict[str, Any]:
    text = (raw or "").strip()
    if not text:
        raise ValueError("JWK configuration is empty")
    if not text.startswith("{"):
        text = base64.b64decode(text).decode("utf-8")
    data = json.loads(text)
    if isinstance(data.get("keys"), list) and data["keys"]:
        data = data["keys"][0]
    if data.get("kty") != "RSA" or not data.get("d"):
        raise ValueError("PARSER_CLIENT_PRIVATE_JWK must be a private RSA JWK")
    if not data.get("kid"):
        raise ValueError('PARSER_CLIENT_PRIVATE_JWK is missing "kid"')
    return data


@lru_cache(maxsize=4)
def _load_key(raw: str):
    jwk = parse_jwk(raw)
    return RSAAlgorithm.from_jwk(json.dumps(jwk)), jwk["kid"]


def make_token(raw_private_jwk: str, audience: str = "parser-api", now: Optional[int] = None) -> str:
    key, kid = _load_key(raw_private_jwk)
    issued = int(now if now is not None else time.time())
    claims = {
        "iss": "linkedin-parser-app",
        "sub": "linkedin-parser-backend",
        "aud": audience,
        "iat": issued,
        "exp": issued + TOKEN_TTL_SECONDS,
    }
    return jwt.encode(claims, key, algorithm="RS256", headers={"kid": kid})


def auth_headers() -> Optional[Dict[str, str]]:
    """Authorization header for parser-api, or None when no client key is configured."""
    raw = os.environ.get("PARSER_CLIENT_PRIVATE_JWK", "")
    if not raw.strip():
        return None
    audience = os.environ.get("PARSER_JWT_AUDIENCE", "").strip() or "parser-api"
    return {"Authorization": f"Bearer {make_token(raw, audience)}"}
