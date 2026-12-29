import React, { useEffect, useRef, useState } from "react";
import { Link, useNavigate } from "react-router-dom";
import { useDispatch, useSelector } from "react-redux";
import { Image } from "react-bootstrap-v5";
import * as EmailValidator from "email-validator";
import { loginAction } from "../../store/action/authAction";
import TabTitle from "../../shared/tab-title/TabTitle";
import { fetchFrontSetting } from "../../store/action/frontSettingAction";
import { Tokens } from "../../constants";
import { createBrowserHistory } from "history";
import {
    getFormattedMessage,
    placeholderText,
} from "../../shared/sharedMethod";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { faEye, faEyeSlash } from "@fortawesome/free-solid-svg-icons";
import "./login.scss";

// Only the email is remembered on this device, never the password.
const REMEMBER_EMAIL_KEY = "sva_login_email";

const Login = () => {
    const navigate = useNavigate();
    const dispatch = useDispatch();
    const history = createBrowserHistory();
    const { frontSetting } = useSelector((state) => state);
    const [showPassword, setShowPassword] = useState(false)
    const [loading, setLoading] = useState(false);
    const [capsLockOn, setCapsLockOn] = useState(false);
    const token = localStorage.getItem(Tokens.ADMIN);
    const savedEmail = localStorage.getItem(REMEMBER_EMAIL_KEY) || "";
    const [rememberEmail, setRememberEmail] = useState(!!savedEmail);
    const emailRef = useRef(null);
    const passwordRef = useRef(null);

    const [loginInputs, setLoginInputs] = useState({
        email: savedEmail,
        password: "",
    });

    useEffect(() => {
        dispatch(fetchFrontSetting());
        if (token) {
            history.push(window.location.pathname);
        }
        // Put the cursor where staff need to type first.
        const first = savedEmail ? passwordRef.current : emailRef.current;
        if (first) first.focus();
    }, []);

    const [errors, setErrors] = useState({
        email: "",
        password: "",
    });

    const handleValidation = () => {
        let errorss = {};
        let isValid = false;
        if (!EmailValidator.validate(loginInputs["email"])) {
            if (!loginInputs["email"]) {
                errorss["email"] = getFormattedMessage(
                    "globally.input.email.validate.label"
                );
            } else {
                errorss["email"] = getFormattedMessage(
                    "globally.input.email.valid.validate.label"
                );
            }
        } else if (!loginInputs["password"]) {
            errorss["password"] = getFormattedMessage(
                "user.input.password.validate.label"
            );
        } else {
            isValid = true;
        }
        setErrors(errorss);
        setLoading(false);
        return isValid;
    };

    const prepareFormData = () => {
        const formData = new FormData();
        formData.append("email", loginInputs.email);
        formData.append("password", loginInputs.password);
        formData.append(
            "language_code",
            localStorage.getItem("updated_language")
        );
        return formData;
    };

    const onLogin = async (e) => {
        e.preventDefault();
        const valid = handleValidation();
        if (valid) {
            setLoading(true);
            if (rememberEmail) {
                localStorage.setItem(REMEMBER_EMAIL_KEY, loginInputs.email);
            } else {
                localStorage.removeItem(REMEMBER_EMAIL_KEY);
            }
            dispatch(
                loginAction(prepareFormData(loginInputs), navigate, setLoading)
            );
            // Keep the email so a wrong password only needs the password again.
            setLoginInputs((inputs) => ({ ...inputs, password: "" }));
            if (passwordRef.current) passwordRef.current.focus();
        }
    };

    const handleChange = (e) => {
        e.persist();
        setLoginInputs((inputs) => ({
            ...inputs,
            [e.target.name]: e.target.value,
        }));
        setErrors("");
    };

    const handleHideShowPassword = (e) => {
        setShowPassword(!showPassword);
    }

    const handleCapsLock = (e) => {
        if (e.getModifierState) {
            setCapsLockOn(e.getModifierState("CapsLock"));
        }
    };

    const companyName =
        frontSetting && frontSetting.value && frontSetting.value.company_name;

    return (
        <div className="sva-login">
            <TabTitle title={placeholderText("login-form.login-btn.label")} />
            <div className="sva-login__bg" aria-hidden="true">
                <span className="sva-login__blob sva-login__blob--1" />
                <span className="sva-login__blob sva-login__blob--2" />
                <span className="sva-login__blob sva-login__blob--3" />
            </div>
            <div className="sva-login__brand" aria-hidden="true">
                <div className="sva-login__brand-inner">
                    {companyName ? (
                        <h2 className="sva-login__brand-name">{companyName}</h2>
                    ) : null}
                    <p className="sva-login__brand-tag">
                        {getFormattedMessage("login-form.tagline.label")}
                    </p>
                </div>
            </div>
            <div className="sva-login__panel">
                <div className="sva-login__card">
                    <div className="text-center sva-login__logo">
                        <Image
                            className="logo-height image login-company-logo"
                            src={
                                frontSetting &&
                                frontSetting.value &&
                                frontSetting.value.logo
                            }
                        />
                    </div>
                    <h1 className="sva-login__title text-center">
                        {getFormattedMessage("login-form.title")}
                    </h1>
                    <form onSubmit={(e) => onLogin(e)} noValidate>
                        <div className="sva-login__field">
                            <label className="form-label" htmlFor="login-email">
                                {getFormattedMessage("globally.input.email.label")}
                                <span className="required" />
                            </label>
                            <input
                                id="login-email"
                                ref={emailRef}
                                placeholder={placeholderText(
                                    "globally.input.email.placeholder.label"
                                )}
                                required
                                value={loginInputs.email}
                                className="form-control form-control-lg"
                                type="email"
                                inputMode="email"
                                name="email"
                                autoComplete="username"
                                autoCapitalize="none"
                                spellCheck="false"
                                onChange={(e) => handleChange(e)}
                            />
                            <span className="text-danger d-block fw-400 fs-small mt-2">
                                {errors["email"] ? errors["email"] : null}
                            </span>
                        </div>

                        <div className="sva-login__field">
                            <div className="d-flex justify-content-between align-items-center">
                                <label className="form-label" htmlFor="login-password">
                                    {getFormattedMessage("user.input.password.label")}
                                    <span className="required" />
                                </label>
                                <Link
                                    to="/forgot-password"
                                    className="link-info fs-6 text-decoration-none mb-2"
                                >
                                    {getFormattedMessage(
                                        "login-form.forgot-password.label"
                                    )}
                                </Link>
                            </div>
                            <div className="input-group">
                                <input
                                    id="login-password"
                                    ref={passwordRef}
                                    className="form-control form-control-lg"
                                    type={showPassword ? "text" : "password"}
                                    name="password"
                                    placeholder={placeholderText(
                                        "user.input.password.placeholder.label"
                                    )}
                                    autoComplete="off"
                                    required
                                    value={loginInputs.password}
                                    onChange={(e) => handleChange(e)}
                                    onKeyUp={handleCapsLock}
                                    onKeyDown={handleCapsLock}
                                />
                                <button
                                    type="button"
                                    className="showpassword sva-login__eye"
                                    onClick={handleHideShowPassword}
                                    aria-label={showPassword ? "Hide password" : "Show password"}
                                    tabIndex={-1}
                                >
                                    <FontAwesomeIcon
                                        icon={showPassword ? faEye : faEyeSlash}
                                        className="top-0 m-0 fa"
                                    />
                                </button>
                            </div>
                            {capsLockOn ? (
                                <span className="sva-login__caps d-block fs-small mt-2">
                                    {getFormattedMessage("login-form.caps-lock.label")}
                                </span>
                            ) : null}
                            <span className="text-danger d-block fw-400 fs-small mt-2">
                                {errors["password"] ? errors["password"] : null}
                            </span>
                        </div>

                        <label className="sva-login__remember form-check">
                            <input
                                type="checkbox"
                                className="form-check-input"
                                checked={rememberEmail}
                                onChange={(e) => setRememberEmail(e.target.checked)}
                            />
                            <span className="form-check-label">
                                {getFormattedMessage("login-form.remember-email.label")}
                            </span>
                        </label>

                        <button
                            type="submit"
                            className="btn btn-primary btn-lg w-100 sva-login__submit"
                            disabled={loading}
                        >
                            {loading ? (
                                <span className="d-inline-flex align-items-center justify-content-center">
                                    <span className="sva-login__spinner" aria-hidden="true" />
                                    {getFormattedMessage("globally.loading.label")}
                                </span>
                            ) : (
                                <span>
                                    {getFormattedMessage("login-form.login-btn.label")}
                                </span>
                            )}
                        </button>
                    </form>
                </div>
            </div>
        </div>
    );
};

export default Login;
