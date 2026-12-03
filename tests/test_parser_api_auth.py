import base64
import json

import jwt
from cryptography.hazmat.primitives.asymmetric import rsa
from jwt.algorithms import RSAAlgorithm

from backend import parser_api_auth


def _keypair(kid="app-1"):
    key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
    private = json.loads(RSAAlgorithm.to_jwk(key))
    private["kid"] = kid
    return key, private


def test_token_is_rs256_signed_and_verifiable():
    key, private = _keypair()
    raw = base64.b64encode(json.dumps(private).encode()).decode()
    token = parser_api_auth.make_token(raw, audience="parser-api", now=1_700_000_000)
    header = jwt.get_unverified_header(token)
    assert header["alg"] == "RS256" and header["kid"] == "app-1"
    claims = jwt.decode(token, key.public_key(), algorithms=["RS256"], audience="parser-api", options={"verify_exp": False})
    assert claims["exp"] - claims["iat"] == parser_api_auth.TOKEN_TTL_SECONDS
    assert claims["iss"] == "linkedin-parser-app"


def test_accepts_raw_json_and_jwks():
    _, private = _keypair("k2")
    assert parser_api_auth.parse_jwk(json.dumps({"keys": [private]}))["kid"] == "k2"


def test_auth_headers_absent_without_key(monkeypatch):
    monkeypatch.delenv("PARSER_CLIENT_PRIVATE_JWK", raising=False)
    assert parser_api_auth.auth_headers() is None


def test_rejects_public_key():
    _, private = _keypair()
    public = {k: private[k] for k in ("kty", "n", "e", "kid")}
    try:
        parser_api_auth.parse_jwk(json.dumps(public))
    except ValueError:
        return
    raise AssertionError("public key must be rejected")
